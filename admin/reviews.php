<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/admin_section_nav.php';
requireLogin(ROLE_ADMIN);

$pdo = getDB();
$schemaRows = $pdo->query("
    SELECT TABLE_NAME, COLUMN_NAME
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN ('reviews', 'review_reports')
")->fetchAll(PDO::FETCH_ASSOC);
$schema = [];
foreach ($schemaRows as $column) {
    $schema[$column['TABLE_NAME']][$column['COLUMN_NAME']] = true;
}

$requiredReviewColumns = ['id', 'booking_id', 'customer_id', 'worker_id', 'rating', 'comment', 'created_at'];
$reviewTableReady = true;
foreach ($requiredReviewColumns as $column) {
    if (!isset($schema['reviews'][$column])) {
        $reviewTableReady = false;
        break;
    }
}
$hasHiddenColumn = isset($schema['reviews']['is_hidden']);
$hasReviewerRole = isset($schema['reviews']['reviewer_role']);
$hasPublishedColumn = isset($schema['reviews']['is_published']);
$reportsReady = isset($schema['review_reports']['review_id'], $schema['review_reports']['status']);
$adminId = (int)($_SESSION['user_id'] ?? 0);

$search = substr(trim((string)($_GET['q'] ?? '')), 0, 120);
$visibility = (string)($_GET['visibility'] ?? 'all');
if (!in_array($visibility, ['all', 'visible', 'hidden'], true)) {
    $visibility = 'all';
}
$ratingFilter = (string)($_GET['rating'] ?? 'all');
if (!in_array($ratingFilter, ['all', 'low', '1', '2', '3', '4', '5'], true)) {
    $ratingFilter = 'all';
}
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 25;
$totalCount = 0;
$totalPages = 1;
$reviews = [];
$summary = ['total' => 0, 'average_visible' => 0, 'low_or_flagged' => 0, 'hidden_count' => 0];
$schemaNotice = '';

if (!$reviewTableReady) {
    $schemaNotice = 'Review moderation is unavailable because the database is missing required review fields. No schema changes were made.';
}
if ($visibility === 'hidden' && !$hasHiddenColumn) {
    $visibility = 'all';
    $schemaNotice = 'Hidden-review filtering and moderation are unavailable because this database has no review visibility field. Existing reviews were left unchanged.';
}

$scopeConditions = [];
if ($hasReviewerRole) {
    $scopeConditions[] = "r.reviewer_role = 'customer'";
}
if ($hasPublishedColumn) {
    $scopeConditions[] = 'r.is_published = 1';
}
$scopeSql = $scopeConditions ? implode(' AND ', $scopeConditions) : '1=1';
$hiddenExpression = $hasHiddenColumn ? 'COALESCE(r.is_hidden, 0)' : '0';
$pendingReportExpression = $reportsReady
    ? "EXISTS (SELECT 1 FROM review_reports pending_report WHERE pending_report.review_id = r.id AND pending_report.status = 'pending')"
    : '0';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $reviewId = filter_var($_POST['review_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $action = (string)($_POST['action'] ?? '');
    $reason = trim((string)($_POST['admin_notes'] ?? ''));

    try {
        if (!$reviewTableReady || !$hasHiddenColumn) {
            throw new DomainException('Review visibility moderation is unavailable until the database supports the is_hidden field.');
        }
        if (!$reviewId || !in_array($action, ['hide', 'restore'], true) || strlen($reason) > 1000) {
            throw new DomainException('Choose a valid review action and keep the audit note under 1,000 characters.');
        }

        $pdo->beginTransaction();
        $reviewQuery = $pdo->prepare("
            SELECT r.id, r.worker_id, r.rating, r.is_hidden, r.comment, r.booking_id
            FROM reviews r
            WHERE r.id = ? AND {$scopeSql}
            FOR UPDATE
        ");
        $reviewQuery->execute([$reviewId]);
        $review = $reviewQuery->fetch(PDO::FETCH_ASSOC);
        if (!$review) {
            throw new DomainException('This customer review is unavailable for moderation.');
        }

        $beforeHidden = (int)$review['is_hidden'];
        $afterHidden = $action === 'hide' ? 1 : 0;
        if ($beforeHidden !== $afterHidden) {
            $update = $pdo->prepare('UPDATE reviews SET is_hidden = ? WHERE id = ?');
            $update->execute([$afterHidden, $reviewId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('The review changed while it was being moderated.');
            }
        }
        if ($afterHidden && $reportsReady) {
            $pendingReportsQuery = $pdo->prepare("SELECT id,reported_by,status,resolved_by,resolved_at,resolution_notes FROM review_reports WHERE review_id=? AND status='pending' FOR UPDATE");
            $pendingReportsQuery->execute([$reviewId]);
            $pendingReports = $pendingReportsQuery->fetchAll(PDO::FETCH_ASSOC);
            $resolutionNotes = $reason !== '' ? $reason : 'Review hidden by administrator; pending report marked removed.';
            $resolveReport = $pdo->prepare("UPDATE review_reports SET status='removed',resolved_by=?,resolved_at=NOW(),resolution_notes=? WHERE id=? AND status='pending'");
            $readResolvedReport = $pdo->prepare('SELECT status,resolved_by,resolved_at,resolution_notes FROM review_reports WHERE id=?');
            $notifyReporter = $pdo->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,'complaint',?) ON DUPLICATE KEY UPDATE id=id");
            foreach ($pendingReports as $report) {
                $reportId = (int)$report['id'];
                $resolveReport->execute([$adminId, $resolutionNotes, $reportId]);
                if ($resolveReport->rowCount() !== 1) {
                    throw new RuntimeException('A review report changed while it was being resolved.');
                }
                $readResolvedReport->execute([$reportId]);
                recordAdminAudit(
                    $pdo,
                    $adminId,
                    'review_report.removed',
                    'review_report',
                    $reportId,
                    $resolutionNotes,
                    ['status'=>$report['status'],'resolved_by'=>$report['resolved_by'],'resolved_at'=>$report['resolved_at'],'resolution_notes'=>$report['resolution_notes']],
                    $readResolvedReport->fetch(PDO::FETCH_ASSOC)
                );
                if ((int)$report['reported_by'] > 0) {
                    $reporterId = (int)$report['reported_by'];
                    $notifyReporter->execute([$reporterId, 'Reported review removed', "An administrator removed the review associated with your report (#{$reportId}).", "review_report:{$reportId}:removed:{$reporterId}"]);
                }
            }
        }

        require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
        SpecificQuoteReviewService::recalculateWorkerAvgRating($pdo, (int)$review['worker_id']);
        $averageQuery = $pdo->prepare('SELECT avg_rating FROM worker_profiles WHERE user_id = ?');
        $averageQuery->execute([(int)$review['worker_id']]);
        $updatedAverage = $averageQuery->fetchColumn();
        $updatedAverage = $updatedAverage === false ? 0.0 : (float)$updatedAverage;

        if ($beforeHidden === $afterHidden) {
            $pdo->commit();
            flash('success', $afterHidden ? 'This review is already hidden; pending reports were resolved and the worker rating was recalculated.' : 'This review is already restored.');
        } else {
            $auditAction = $afterHidden ? 'review.hidden' : 'review.unhidden';
            recordAdminAudit(
                $pdo,
                $adminId,
                $auditAction,
                'review',
                (int)$reviewId,
                $reason !== '' ? $reason : null,
                ['is_hidden' => $beforeHidden, 'rating' => (int)$review['rating']],
                ['is_hidden' => $afterHidden, 'worker_avg_rating' => $updatedAverage]
            );
            $pdo->commit();
            flash('success', $afterHidden
                ? 'Review hidden from public ratings; the worker’s cached average was recalculated.'
                : 'Review restored to public ratings; the worker’s cached average was recalculated.');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof DomainException) {
            flash('error', $exception->getMessage());
        } else {
            error_log('Review moderation failed: ' . $exception->getMessage());
            flash('error', 'Unable to update this review. No moderation changes were saved.');
        }
    }

    redirect('/admin/reviews.php?' . http_build_query([
        'visibility' => $_POST['return_visibility'] ?? 'all',
        'rating' => $_POST['return_rating'] ?? 'all',
        'q' => $_POST['return_q'] ?? '',
        'page' => max(1, (int)($_POST['return_page'] ?? 1)),
    ]));
}

if ($reviewTableReady) {
    $summaryQuery = $pdo->query("
        SELECT COUNT(*) AS total,
               AVG(CASE WHEN {$hiddenExpression} = 0 THEN r.rating ELSE NULL END) AS average_visible,
               COALESCE(SUM(CASE WHEN r.rating <= 2 OR ({$pendingReportExpression}) THEN 1 ELSE 0 END), 0) AS low_or_flagged,
               COALESCE(SUM(CASE WHEN {$hiddenExpression} = 1 THEN 1 ELSE 0 END), 0) AS hidden_count
        FROM reviews r
        WHERE {$scopeSql}
    ");
    $summary = $summaryQuery->fetch(PDO::FETCH_ASSOC) ?: $summary;

    $conditions = $scopeConditions;
    $params = [];
    if ($visibility === 'visible') {
        $conditions[] = "{$hiddenExpression} = 0";
    } elseif ($visibility === 'hidden') {
        $conditions[] = "{$hiddenExpression} = 1";
    }
    if ($ratingFilter === 'low') {
        $conditions[] = '(r.rating <= 2 OR (' . $pendingReportExpression . '))';
    } elseif ($ratingFilter !== 'all') {
        $conditions[] = 'r.rating = ?';
        $params[] = (int)$ratingFilter;
    }
    if ($search !== '') {
        $searchLike = '%' . $search . '%';
        $searchCondition = '(CAST(b.id AS CHAR) LIKE ? OR customer.name LIKE ? OR worker.name LIKE ? OR COALESCE(r.comment, \'\') LIKE ?';
        array_push($params, $searchLike, $searchLike, $searchLike, $searchLike);
        if ($reportsReady && isset($schema['review_reports']['reason'])) {
            $searchCondition .= " OR EXISTS (SELECT 1 FROM review_reports searched_report WHERE searched_report.review_id = r.id AND searched_report.reason LIKE ?)";
            $params[] = $searchLike;
        }
        $conditions[] = $searchCondition . ')';
    }
    $whereSql = $conditions ? implode(' AND ', $conditions) : '1=1';
    $joinSql = "
        FROM reviews r
        JOIN bookings b ON b.id = r.booking_id
        JOIN users customer ON customer.id = r.customer_id
        JOIN users worker ON worker.id = r.worker_id
    ";
    $countQuery = $pdo->prepare("SELECT COUNT(*) {$joinSql} WHERE {$whereSql}");
    $countQuery->execute($params);
    $totalCount = (int)$countQuery->fetchColumn();
    $totalPages = max(1, (int)ceil($totalCount / $limit));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $limit;
    $reportJoin = $reportsReady
        ? "LEFT JOIN (SELECT review_id, COUNT(*) AS pending_reports FROM review_reports WHERE status = 'pending' GROUP BY review_id) report_counts ON report_counts.review_id = r.id"
        : '';
    $hiddenSelect = $hasHiddenColumn ? 'COALESCE(r.is_hidden, 0)' : '0';
    $reportSelect = $reportsReady ? 'COALESCE(report_counts.pending_reports, 0)' : '0';
    $listQuery = $pdo->prepare("
        SELECT r.id, r.booking_id, r.rating, r.comment, r.created_at,
               {$hiddenSelect} AS is_hidden,
               {$reportSelect} AS pending_reports,
               customer.name AS customer_name,
               worker.name AS worker_name
        {$joinSql}
        {$reportJoin}
        WHERE {$whereSql}
        ORDER BY r.created_at DESC, r.id DESC
        LIMIT {$limit} OFFSET {$offset}
    ");
    $listQuery->execute($params);
    $reviews = $listQuery->fetchAll(PDO::FETCH_ASSOC);
}

$pageTitle = 'Review Moderation';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1><?= svgIcon('star', 28, 'icon-md') ?> Review Moderation</h1>
    <p>Review published customer feedback, investigate low ratings and reports, and manage public visibility.</p>
  </div>
  <a class="btn btn-outline" href="<?= BASE_URL ?>/admin/complaints.php?tab=reports">Open review reports</a>
</div>

<?php adminSectionNav('moderation'); ?>

<?php $errorFlash = getFlash('error'); if ($errorFlash): ?><div class="alert alert-danger alert-persistent" role="alert" aria-live="polite"><?= e($errorFlash) ?></div><?php endif; ?>
<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>
<?php if ($schemaNotice !== ''): ?><div class="alert alert-warning" role="status"><?= e($schemaNotice) ?></div><?php endif; ?>
<?php if (!$reportsReady && $reviewTableReady): ?><div class="alert alert-info" role="status">Review reports are unavailable in this database; low-rating moderation remains available.</div><?php endif; ?>

<div class="admin-metric-strip" aria-label="Review summary">
  <a class="admin-metric" href="<?= BASE_URL ?>/admin/reviews.php?visibility=all"><span>Total customer reviews</span><strong><?= number_format((int)$summary['total']) ?></strong></a>
  <a class="admin-metric" href="<?= BASE_URL ?>/admin/reviews.php?visibility=visible"><span>Average platform rating</span><strong><?= number_format((float)$summary['average_visible'], 1) ?><small> / 5</small></strong></a>
  <a class="admin-metric" href="<?= BASE_URL ?>/admin/reviews.php?rating=low"><span>Low-rated / flagged (≤2 stars)</span><strong><?= number_format((int)$summary['low_or_flagged']) ?></strong></a>
  <a class="admin-metric" href="<?= BASE_URL ?>/admin/reviews.php?visibility=hidden"><span>Hidden reviews</span><strong><?= number_format((int)$summary['hidden_count']) ?></strong></a>
</div>

<section class="admin-panel" aria-labelledby="review-queue-title">
  <div class="admin-workspace-head">
    <div><h2 id="review-queue-title">Customer review queue</h2><p>Only published customer reviews are listed. Hiding or restoring a review recalculates the worker’s cached average.</p></div>
  </div>
  <form method="GET" class="admin-filterbar" style="margin:1rem 0">
    <label>Search reviews
      <input class="form-control" type="search" name="q" maxlength="120" value="<?= e($search) ?>" placeholder="Booking, customer, worker, comment">
    </label>
    <label>Visibility
      <select class="form-control" name="visibility">
        <option value="all" <?= $visibility === 'all' ? 'selected' : '' ?>>All reviews</option>
        <option value="visible" <?= $visibility === 'visible' ? 'selected' : '' ?>>Visible</option>
        <?php if ($hasHiddenColumn): ?><option value="hidden" <?= $visibility === 'hidden' ? 'selected' : '' ?>>Hidden</option><?php endif; ?>
      </select>
    </label>
    <label>Rating
      <select class="form-control" name="rating">
        <option value="all" <?= $ratingFilter === 'all' ? 'selected' : '' ?>>All ratings</option>
        <option value="low" <?= $ratingFilter === 'low' ? 'selected' : '' ?>>Low-rated or reported (≤2)</option>
        <?php for ($stars = 1; $stars <= 5; $stars++): ?>
          <option value="<?= $stars ?>" <?= $ratingFilter === (string)$stars ? 'selected' : '' ?>><?= $stars ?> / 5 stars</option>
        <?php endfor; ?>
      </select>
    </label>
    <button class="btn btn-primary btn-sm" type="submit">Apply filters</button>
    <a class="btn btn-ghost btn-sm" href="<?= BASE_URL ?>/admin/reviews.php">Clear</a>
  </form>

  <p class="admin-report-caption"><?= number_format($totalCount) ?> review<?= $totalCount === 1 ? '' : 's' ?><?= $search !== '' || $visibility !== 'all' || $ratingFilter !== 'all' ? ' match these filters' : '' ?>.</p>
  <?php if (!$reviews): ?>
    <div class="admin-empty">No customer reviews match these filters.</div>
  <?php else: ?>
    <div class="admin-table-scroll admin-review-scroll">
      <table class="table admin-review-table">
        <thead><tr><th>Booking ID</th><th>Customer</th><th>Worker</th><th>Star rating</th><th>Comment</th><th>Date</th><th>Visibility</th><th>Moderation</th></tr></thead>
        <tbody>
        <?php foreach ($reviews as $review): ?>
          <tr>
            <td data-label="Booking ID"><a href="<?= BASE_URL ?>/admin/bookings.php?q=<?= (int)$review['booking_id'] ?>" class="tabular-nums" style="font-weight:700;">#<?= (int)$review['booking_id'] ?></a><small class="admin-review-subline tabular-nums">Review #<?= (int)$review['id'] ?></small>
              <?php if ((int)$review['pending_reports'] > 0): ?><a href="<?= BASE_URL ?>/admin/complaints.php?tab=reports" class="badge badge-danger tabular-nums" style="text-decoration:none;"><?= (int)$review['pending_reports'] ?> pending report<?= (int)$review['pending_reports'] === 1 ? '' : 's' ?></a><?php endif; ?>
            </td>
            <td data-label="Customer"><a href="<?= BASE_URL ?>/admin/users.php?q=<?= urlencode((string)$review['customer_name']) ?>"><?= e($review['customer_name']) ?></a></td>
            <td data-label="Worker"><a href="<?= BASE_URL ?>/admin/users.php?q=<?= urlencode((string)$review['worker_name']) ?>"><?= e($review['worker_name']) ?></a></td>
            <td data-label="Star rating"><span class="admin-review-stars" aria-hidden="true"><?= str_repeat(svgIcon('star', 14), (int)$review['rating']) ?></span><span class="admin-review-rating"><?= (int)$review['rating'] ?> / 5</span></td>
            <td data-label="Comment"><div class="admin-review-comment"><?= trim((string)$review['comment']) !== '' ? e($review['comment']) : '<span class="admin-review-subline">No written comment</span>' ?></div></td>
            <td data-label="Date"><?= e(date('M j, Y', strtotime((string)$review['created_at']))) ?></td>
            <td data-label="Visibility">
              <?php if ((int)$review['is_hidden']): ?><span class="badge badge-neutral">Hidden</span>
              <?php else: ?><span class="badge badge-success">Public</span><?php endif; ?>
            </td>
            <td data-label="Moderation">
              <?php if (!$hasHiddenColumn): ?>
                <span class="admin-review-subline">Visibility field unavailable</span>
              <?php else: ?>
                <form method="POST" class="admin-review-actions">
                  <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
                  <input type="hidden" name="review_id" value="<?= (int)$review['id'] ?>">
                  <input type="hidden" name="return_visibility" value="<?= e($visibility) ?>">
                  <input type="hidden" name="return_rating" value="<?= e($ratingFilter) ?>">
                  <input type="hidden" name="return_q" value="<?= e($search) ?>">
                  <input type="hidden" name="return_page" value="<?= (int)$page ?>">
                  <label class="sr-only" for="review-note-<?= (int)$review['id'] ?>">Optional audit note</label>
                  <textarea class="form-control" id="review-note-<?= (int)$review['id'] ?>" name="admin_notes" rows="3" maxlength="1000" placeholder="Optional audit note"></textarea>
                  <?php if ((int)$review['is_hidden']): ?>
                    <button class="btn btn-outline btn-sm" type="submit" name="action" value="restore" data-confirm="Restore this review to public ratings?">Restore review</button>
                  <?php else: ?>
                    <button class="btn btn-danger btn-sm" type="submit" name="action" value="hide" data-confirm="Hide this review from public ratings?">Hide review</button>
                  <?php endif; ?>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

  <?php if ($totalPages > 1): ?>
    <nav class="admin-pager" aria-label="Review pages">
      <span>Page <?= $page ?> of <?= $totalPages ?></span>
      <div class="admin-pager-links">
        <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="?<?= e(http_build_query(['q' => $search, 'visibility' => $visibility, 'rating' => $ratingFilter, 'page' => $page - 1])) ?>">Previous</a><?php endif; ?>
        <?php if ($page < $totalPages): ?><a class="btn btn-ghost btn-sm" href="?<?= e(http_build_query(['q' => $search, 'visibility' => $visibility, 'rating' => $ratingFilter, 'page' => $page + 1])) ?>">Next</a><?php endif; ?>
      </div>
    </nav>
  <?php endif; ?>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>
