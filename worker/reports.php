<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_WORKER);
require_once __DIR__ . '/../includes/payment_acknowledgment_view.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
require_once __DIR__ . '/../includes/booking_reviews.php';
$user = getCurrentUser();
$pdo  = getDB();
$wp   = getCurrentWorkerProfile();

// ── Action Handlers (Review replies & reports) ───────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    verifyCsrf();

    $pubReviewFilter = SpecificQuoteReviewService::publishedWorkerReviewSql($pdo);

    if ($_POST['action'] === 'submit_legacy_customer_review') {
        try {
            $created = submitLegacyWorkerReview($pdo, (int)$user['id'], (int)($_POST['booking_id'] ?? 0), $_POST);
            flash('success', $created ? 'Your review of the customer was submitted.' : 'You already submitted a review for this booking.');
        } catch (Throwable $e) {
            flash('error', $e instanceof DomainException || $e instanceof InvalidArgumentException
                ? $e->getMessage() : 'Could not submit your customer review. Please try again.');
            if ($e instanceof PDOException) error_log('Legacy worker review submission failed: ' . $e->getMessage());
        }
        redirect('/worker/reports.php#completed-jobs');
    }

    if ($_POST['action'] === 'reply_review') {
        $reviewId = (int)($_POST['review_id'] ?? 0);
        $reply = trim($_POST['worker_reply'] ?? '');

        $stmt = $pdo->prepare("SELECT id, worker_reply FROM reviews WHERE id=? AND worker_id=? AND {$pubReviewFilter}");
        $stmt->execute([$reviewId, $user['id']]);
        $review = $stmt->fetch();

        if ($review && empty($review['worker_reply'])) {
            $reply = mb_substr($reply, 0, 2000);
            if ($reply !== '') {
                $pdo->prepare("UPDATE reviews SET worker_reply=?, worker_replied_at=NOW() WHERE id=? AND worker_id=? AND {$pubReviewFilter}")->execute([$reply, $reviewId, $user['id']]);
                flash('success', 'Your reply was published successfully.');
            }
        }
    }

    if ($_POST['action'] === 'report_review') {
        $reviewId = (int)($_POST['review_id'] ?? 0);
        $reason = trim($_POST['reason'] ?? '');
        $isAjaxReport = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
            && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        $reportSaved = false;

        if ($reviewId > 0 && $reason !== '') {
            $pdo->beginTransaction();
            try {
                // Serializing on the published review makes retries and parallel reports one pending action.
                $stmt = $pdo->prepare("SELECT id FROM reviews WHERE id=? AND worker_id=? AND {$pubReviewFilter} FOR UPDATE");
                $stmt->execute([$reviewId, $user['id']]);
                if ($stmt->fetch()) {
                    $existing = $pdo->prepare("SELECT id FROM review_reports WHERE review_id=? AND reported_by=? AND status='pending' LIMIT 1");
                    $existing->execute([$reviewId, $user['id']]);
                    if (!$existing->fetchColumn()) {
                        $pdo->prepare('INSERT INTO review_reports (review_id, reported_by, reason, status) VALUES (?, ?, ?, "pending")')->execute([$reviewId, $user['id'], mb_substr($reason, 0, 255)]);
                        $reportId = (int)$pdo->lastInsertId();
                        $adminIds = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
                        if ($adminIds) {
                            $adminTitle = 'Review Flagged for Moderation';
                            $adminLink = BASE_URL . '/admin/reviews.php';
                            $adminBody = 'Worker ' . ($user['name'] ?? 'account') . ' flagged Review #' . $reviewId . ' for administrator moderation. Open ' . $adminLink;
                            foreach ($adminIds as $adminId) {
                                try {
                                    $pdo->prepare(
                                        'INSERT INTO notifications (user_id, type, title, message, dedupe_key)
                                         VALUES (?, "complaint", ?, ?, ?)
                                         ON DUPLICATE KEY UPDATE id = id'
                                    )->execute([
                                        (int)$adminId,
                                        $adminTitle,
                                        $adminBody,
                                        "review_report:{$reportId}:admin:" . (int)$adminId,
                                    ]);
                                } catch (Throwable $notifErr) {
                                    try {
                                        $pdo->prepare('INSERT INTO notifications (user_id, type, title, message) VALUES (?, "complaint", ?, ?)')
                                            ->execute([(int)$adminId, $adminTitle, $adminBody]);
                                    } catch (Throwable $ignored) {}
                                }
                            }
                        }
                    }
                    $reportSaved = true;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            if ($reportSaved && !$isAjaxReport) flash('success', 'Review reported. Our team will review it shortly.');
        }
        if ($isAjaxReport) {
            header('Content-Type: application/json');
            http_response_code($reportSaved ? 200 : 422);
            echo json_encode(['success' => $reportSaved,
                'message' => $reportSaved ? 'Review reported. Our team will review it shortly.' : 'This review could not be reported.']);
            exit;
        }
    }

    redirect('/worker/reports.php#reviews');
}

// ── Job summary ─────────────────────────────────────────────
$jobStats = $pdo->prepare("
    SELECT
        COUNT(*)                                                        AS total_jobs,
        SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END)            AS completed,
        SUM(CASE WHEN status='cancelled' THEN 1 ELSE 0 END)            AS cancelled,
        SUM(CASE WHEN status='cancelled' AND cancelled_by='worker' THEN 1 ELSE 0 END) AS worker_cancelled,
        SUM(CASE WHEN status IN ('accepted','arrived','in_progress') THEN 1 ELSE 0 END) AS active
    FROM bookings
    WHERE worker_id = ?
");
$jobStats->execute([$user['id']]);
$jobStats = $jobStats->fetch();
$noShowStmt = $pdo->prepare("
    SELECT COUNT(*) FROM complaints
    WHERE against_id=? AND complaint_type='worker_no_show' AND status='upheld'
");
$noShowStmt->execute([$user['id']]);
$upheldWorkerNoShows = (int)$noShowStmt->fetchColumn();

// ── Completed jobs list (paginated) ─────────────────────────
$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 10;
$offset = ($page - 1) * $limit;

$totalCompleted = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE worker_id=? AND status='completed'");
$totalCompleted->execute([$user['id']]);
$totalCompleted = (int)$totalCompleted->fetchColumn();
$totalPages = ceil($totalCompleted / $limit);

$scopeSql = BookingPricing::serviceScopeSql('b', 'c');
$totalSql = BookingPricing::displayTotalSql('b');
$reviewRolesReady = SpecificQuoteReviewService::schemaReady($pdo);
$workerReviewSelect = $reviewRolesReady ? 'wr.id AS worker_review_id, wr.rating AS worker_review_rating, wr.comment AS worker_review_comment,' : 'NULL AS worker_review_id, NULL AS worker_review_rating, NULL AS worker_review_comment,';
$workerReviewJoin = $reviewRolesReady ? "LEFT JOIN reviews wr ON wr.booking_id=b.id AND wr.reviewer_role='worker' AND wr.is_hidden=0 AND wr.is_published=1" : '';
$completedJobs = $pdo->prepare("
    SELECT b.id, b.customer_id, b.booking_model, b.accepted_quotation_id, b.scheduled_at, b.updated_at, b.address,
           b.estimated_labor_cost AS legacy_estimated_labor_cost,
           {$totalSql} AS estimated_labor_cost,
           {$scopeSql} AS cat_name, c.icon AS cat_icon,
           u.name AS customer_name,
           {$workerReviewSelect} r.rating, r.comment
    FROM bookings b
    LEFT JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.customer_id = u.id
    LEFT JOIN reviews r ON r.booking_id = b.id AND " . SpecificQuoteReviewService::publishedWorkerReviewSql($pdo, 'r') . "
    {$workerReviewJoin}
    WHERE b.worker_id = ? AND b.status = 'completed'
    ORDER BY b.updated_at DESC
    LIMIT ? OFFSET ?
");
$completedJobs->execute([$user['id'], $limit, $offset]);
$completedJobs = $completedJobs->fetchAll();

$paymentInstalled = PaymentAcknowledgmentService::installed($pdo);
$paymentSummary = PaymentAcknowledgmentService::getWorkerEarningsSummary($pdo, (int)$user['id']);
$completedJobPayments = $completedJobs
    ? PaymentAcknowledgmentService::getForBookings($pdo, array_column($completedJobs, 'id'))
    : [];

$earningsStatusFilter = is_string($_GET['payment_status'] ?? null) ? $_GET['payment_status'] : 'all';
if (!in_array($earningsStatusFilter, ['all', 'confirmed', 'pending_customer', 'not_received', 'disputed'], true)) {
    $earningsStatusFilter = 'all';
}
$earningsPage = max(1, (int)($_GET['epage'] ?? 1));
$earningsLimit = 10;
$earningsHistoryData = PaymentAcknowledgmentService::getWorkerEarningsHistory(
    $pdo,
    (int)$user['id'],
    $earningsLimit,
    ($earningsPage - 1) * $earningsLimit,
    $earningsStatusFilter
);
$earningsTotalCount = $earningsHistoryData['total'];
$earningsHistoryRows = $earningsHistoryData['rows'];
$earningsTotalPages = max(1, (int)ceil($earningsTotalCount / $earningsLimit));

// ── Reviews received (Detailed) ──────────────────────────────
$reviews = $pdo->prepare("
    SELECT r.id, r.rating, r.punctuality_rating, r.quality_rating, r.communication_rating,
           r.comment, r.worker_reply, r.worker_replied_at, r.created_at,
           u.name AS customer_name,
           b.id AS booking_id, b.scheduled_at,
           {$scopeSql} AS cat_name, c.icon AS cat_icon
    FROM reviews r
    JOIN users u ON r.customer_id = u.id
    JOIN bookings b ON r.booking_id = b.id
    LEFT JOIN categories c ON b.category_id = c.id
    WHERE r.worker_id = ? AND " . SpecificQuoteReviewService::publishedWorkerReviewSql($pdo, 'r') . "
    ORDER BY r.created_at DESC
");
$reviews->execute([$user['id']]);
$reviews = $reviews->fetchAll();

$liveReviewCount = count($reviews);
$liveAvgRating = $liveReviewCount > 0
    ? round(array_sum(array_map(static fn(array $review): float => (float)$review['rating'], $reviews)) / $liveReviewCount, 2)
    : 0.0;

// Rating distribution
$ratingDist = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
foreach ($reviews as $r) {
    $ratingDist[(int)$r['rating']]++;
}

// Monthly jobs (last 6 months)
$monthlyJobs = $pdo->prepare("
    SELECT DATE_FORMAT(updated_at,'%b %Y') AS label,
           DATE_FORMAT(updated_at,'%Y-%m') AS mo,
           COUNT(*) AS jobs
    FROM bookings
    WHERE worker_id = ? AND status = 'completed'
      AND updated_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
    GROUP BY mo, label ORDER BY mo
");
$monthlyJobs->execute([$user['id']]);
$monthlyJobs = $monthlyJobs->fetchAll();

$workerNoShowComplaintsStmt = $pdo->prepare("
    SELECT c.id,c.booking_id,c.complainant_id,c.against_id,c.complaint_type,c.subject,c.description,c.status,c.admin_notes,c.updated_at,c.respondent_reply,c.respondent_replied_at,c.created_at,
           customer.name AS customer_name
    FROM complaints c
    JOIN users customer ON customer.id=c.complainant_id
    WHERE c.against_id=? OR c.complainant_id=?
    ORDER BY FIELD(c.status,'open','under_review','upheld','not_upheld','resolved','dismissed'), c.created_at DESC
    LIMIT 20
");
$workerNoShowComplaintsStmt->execute([$user['id'], $user['id']]);
$workerNoShowComplaints = $workerNoShowComplaintsStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Reports & Earnings';
$extraHead = '<link rel="stylesheet" href="' . e(BASE_URL) . '/assets/css/worker_phase3b.css?v=' . filemtime(__DIR__ . '/../assets/css/worker_phase3b.css') . '">';
$shellModule = BASE_URL . '/assets/js/shell_pages/worker_reports.js?v=' . filemtime(__DIR__ . '/../assets/js/shell_pages/worker_reports.js');
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header worker-page-header worker-reports-header">
  <div>
    <h1>Reports &amp; Earnings</h1>
    <p>Track completed jobs, cash acknowledgments, and customer reviews.</p>
  </div>
  <span style="font-size:.75rem;color:var(--text-muted)">As of <?= date('M d, Y') ?></span>
</div>

<?php $flashSuccess = getFlash('success'); if ($flashSuccess): ?>
<div class="alert alert-success" style="margin-bottom:1.5rem;"><?= e($flashSuccess) ?></div>
<?php endif; ?>
<?php $flashError = getFlash('error'); if ($flashError): ?>
<div class="alert alert-danger" role="alert" aria-live="polite" style="margin-bottom:1.5rem;"><?= e($flashError) ?></div>
<?php endif; ?>

<nav class="worker-report-jumps" role="tablist" aria-label="Report sections">
  <a href="#completed-jobs" role="tab" data-tab-target="#completed-jobs" data-tab-group="worker-reports" aria-selected="true" class="is-active">Completed jobs <span><?= (int)$totalCompleted ?></span></a>
  <?php if($paymentInstalled): ?><a href="#earnings-history" role="tab" data-tab-target="#earnings-history" data-tab-group="worker-reports" aria-selected="false">Cash history <span><?= (int)$earningsTotalCount ?></span></a><?php endif; ?>
  <a href="#reviews" role="tab" data-tab-target="#reviews" data-tab-group="worker-reports" aria-selected="false">Customer reviews <span><?= count($reviews) ?></span></a>
</nav>

<?php if ($workerNoShowComplaints): ?>
<section class="card mb-3" aria-labelledby="worker-no-show-title">
  <h2 id="worker-no-show-title" style="font-size:1.2rem;margin-bottom:.25rem;">Complaints &amp; Dispute Cases</h2>
  <p style="font-size:.86rem;color:var(--text-secondary);margin-bottom:.75rem;">Track open and resolved disputes linked to your bookings, submit your statement when requested, and view administrator decisions.</p>
  <?php foreach ($workerNoShowComplaints as $complaint):
    $wcStatus = (string)($complaint['status'] ?? 'open');
    $wcBadge = match ($wcStatus) {
      'resolved', 'not_upheld', 'dismissed' => 'badge-success',
      'under_review' => 'badge-warning',
      default => 'badge-danger',
    };
    $wcOpen = in_array($wcStatus, ['open', 'under_review'], true);
    $wcIsRespondent = (int)$complaint['against_id'] === (int)$user['id'];
  ?>
  <article style="border-top:1px solid var(--border);padding:.85rem 0">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;flex-wrap:wrap;margin-bottom:.35rem;">
      <h3 style="font-size:.95rem;margin:0;">Complaint #<?= (int)$complaint['id'] ?> · Booking #<?= (int)$complaint['booking_id'] ?> <small style="color:var(--text-muted);font-weight:500;">(<?= e(ucwords(str_replace('_', ' ', (string)$complaint['complaint_type']))) ?>)</small></h3>
      <span class="badge <?= $wcBadge ?>"><?= e(ucwords(str_replace('_', ' ', $wcStatus))) ?></span>
    </div>
    <p style="margin:.2rem 0 .35rem;font-size:.86rem;"><strong><?= e($complaint['subject']) ?></strong> — filed by <?= e($complaint['customer_name']) ?> on <?= e(date('M d, Y g:i A', strtotime($complaint['created_at']))) ?></p>
    <p style="white-space:pre-wrap;font-size:.86rem;margin:0 0 .5rem;"><?= e($complaint['description']) ?></p>
    <?php if (!empty($complaint['admin_notes'])): ?>
      <div class="alert alert-info" style="margin:.5rem 0;">
        <strong>Administrator Decision<?= !empty($complaint['updated_at']) ? ' (' . e(date('M d, Y', strtotime($complaint['updated_at']))) . ')' : '' ?>:</strong>
        <p style="white-space:pre-wrap;margin:.3rem 0 0;"><?= e($complaint['admin_notes']) ?></p>
      </div>
    <?php endif; ?>
    <?php if ($complaint['respondent_reply'] !== null): ?>
      <div class="alert alert-info" style="margin:.5rem 0 0;">
        <strong>Your statement was submitted<?= $complaint['respondent_replied_at'] ? ' on ' . e(date('M d, Y g:i A', strtotime($complaint['respondent_replied_at']))) : '' ?>.</strong>
        <p style="white-space:pre-wrap;margin:.35rem 0 0"><?= e($complaint['respondent_reply']) ?></p>
      </div>
    <?php elseif ($wcOpen && $wcIsRespondent): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/complaints.php" data-complaint-reply class="no-loader" style="display:grid;gap:.5rem;margin-top:.5rem;">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="reply">
        <input type="hidden" name="complaint_id" value="<?= (int)$complaint['id'] ?>">
        <label for="worker-complaint-reply-<?= (int)$complaint['id'] ?>">Your one-time statement to the administrator</label>
        <textarea id="worker-complaint-reply-<?= (int)$complaint['id'] ?>" name="reply" class="form-control" rows="3" minlength="5" maxlength="2000" required></textarea>
        <div data-reply-error class="alert alert-danger" role="alert" aria-live="polite" hidden></div>
        <button type="submit" class="btn btn-primary btn-sm">Submit statement once</button>
      </form>
    <?php endif; ?>
  </article>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<!-- ── KPI Cards ──────────────────────────────────────────── -->
<div class="kpi-grid" data-worker-report-metrics>
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Jobs Completed</span>
      <span class="kpi-value"><?= (int)($jobStats['completed'] ?? 0) ?></span>
      <span class="kpi-change up">▲ <?= (int)($jobStats['active'] ?? 0) ?> currently active</span>
    </div>
    <div class="kpi-icon green"><?= svgIcon('checkmark', 28) ?></div>
  </div>
  <a class="kpi-card" href="#reviews" style="text-decoration:none;color:inherit;cursor:pointer;" title="Jump to customer reviews">
    <div class="kpi-info">
      <span class="kpi-label">Avg Rating</span>
      <span class="kpi-value" style="display:inline-flex;align-items:center;gap:4px;"><?= number_format($liveAvgRating, 1) ?> <?= svgIcon('star', 18) ?></span>
      <span class="kpi-change up">From <?= count($reviews) ?> reviews</span>
    </div>
    <div class="kpi-icon purple"><?= svgIcon('star', 28) ?></div>
  </a>
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Cancelled Jobs</span>
      <span class="kpi-value"><?= (int)($jobStats['cancelled'] ?? 0) ?></span>
      <span class="kpi-change <?= ($jobStats['cancelled'] ?? 0) > 0 ? 'down' : 'up' ?>">
        <?= (int)($jobStats['worker_cancelled'] ?? 0) ?> by you · <?= (int)($jobStats['total_jobs'] ?? 0) ?> total
      </span>
    </div>
    <div class="kpi-icon blue"><?= svgIcon('clipboard', 28) ?></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">No-Show Reports</span>
      <span class="kpi-value"><?= $upheldWorkerNoShows ?></span>
      <span class="kpi-change">Adjudicated worker no-shows</span>
    </div>
    <div class="kpi-icon blue"><?= svgIcon('alert', 28) ?></div>
  </div>
</div>

<?php if ($paymentInstalled): ?>
<div class="worker-payment-summary-strip" aria-label="Worker cash payment totals">
  <div class="worker-payment-summary-card">
    <div class="kpi-info">
      <span class="kpi-label">Total Mutually Acknowledged Cash Earnings</span>
      <span class="kpi-value payment-money">₱<?= number_format($paymentSummary['confirmed_total'], 2) ?></span>
      <span class="kpi-change up"><?= (int)$paymentSummary['confirmed_count'] ?> confirmed <?= (int)$paymentSummary['confirmed_count'] === 1 ? 'payment' : 'payments' ?></span>
    </div>
    <div class="kpi-icon green"><?= svgIcon('money', 24) ?></div>
  </div>
  <div class="worker-payment-summary-card">
    <div class="kpi-info">
      <span class="kpi-label">Pending Cash Acknowledgments</span>
      <span class="kpi-value payment-money"><?= (int)$paymentSummary['pending_count'] ?></span>
      <span class="kpi-change">₱<?= number_format($paymentSummary['pending_amount'], 2) ?> awaiting customer response</span>
    </div>
    <div class="kpi-icon yellow"><?= svgIcon('time', 24) ?></div>
  </div>
  <div class="worker-payment-summary-card">
    <div class="kpi-info">
      <span class="kpi-label">Unrecorded / Not Yet Received</span>
      <span class="kpi-value payment-money"><?= (int)$paymentSummary['unrecorded_completed_count'] + (int)$paymentSummary['not_received_count'] ?></span>
      <span class="kpi-change"><?= (int)$paymentSummary['disputed_count'] ?> disputed</span>
    </div>
    <div class="kpi-icon blue"><?= svgIcon('clipboard', 24) ?></div>
  </div>
</div>
<?php endif; ?>

<!-- ── Jobs Chart + Rating Breakdown ─────────────────────── -->
<?php if ($monthlyJobs || $reviews): ?>
<div class="reports-charts-grid">

  <!-- Monthly jobs chart -->
  <?php if ($monthlyJobs): ?>
  <div class="chart-card">
    <h3 style="margin-bottom:1rem">Completed Jobs — Last 6 Months</h3>
    <div class="chart-wrap" style="height:220px"><canvas id="jobsChart"></canvas></div>
  </div>
  <?php endif; ?>

  <!-- Rating breakdown -->
  <?php if ($reviews): ?>
  <a href="#reviews" class="card" style="text-decoration:none;color:inherit;display:block;cursor:pointer;" title="Jump to customer reviews">
    <h3 style="margin-bottom:1.25rem;display:flex;align-items:center;gap:6px;"><?= svgIcon('star', 18) ?> Rating Breakdown</h3>
    <div style="display:flex;flex-direction:column;gap:.625rem">
      <?php for ($s = 5; $s >= 1; $s--): ?>
      <?php $cnt = $ratingDist[$s]; $total = max(1, count($reviews)); $pct = round($cnt/$total*100); ?>
      <div style="display:flex;align-items:center;gap:.75rem;font-size:.875rem">
        <span style="color:var(--color-warning);width:28px;text-align:right;font-weight:600;display:inline-flex;align-items:center;justify-content:flex-end;gap:2px;"><?= $s ?><?= svgIcon('star', 12) ?></span>
        <div style="flex:1;height:10px;background:var(--bg-secondary);border-radius:999px;overflow:hidden">
          <div style="height:100%;width:<?= $pct ?>%;background:var(--color-warning);border-radius:999px;transition:width .6s"></div>
        </div>
        <span style="color:var(--text-muted);width:28px;text-align:right"><?= $cnt ?></span>
      </div>
      <?php endfor; ?>
    </div>
    <div style="margin-top:1.25rem;padding-top:1rem;border-top:1px solid var(--border);text-align:center">
      <div class="worker-rating-text" style="font-size:1.25rem;font-weight:800;"><?= number_format($liveAvgRating, 1) ?></div>
      <div style="font-size:.75rem;color:var(--text-muted);margin-top:.25rem">out of 5.0 · <?= count($reviews) ?> reviews</div>
    </div>
  </a>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- ── Completed Jobs Table ─────────────────────────────── -->
<div id="completed-jobs" role="tabpanel" data-tab-group="worker-reports" class="table-wrapper" style="margin-bottom:1.5rem">
  <div class="table-header">
    <h3 style="display:flex;align-items:center;gap:6px;"><?= svgIcon('checkmark', 20) ?> Completed Jobs <span class="badge badge-neutral"><?= $totalCompleted ?></span></h3>
  </div>
  <?php if (empty($completedJobs)): ?>
  <div class="empty-state" style="padding:3rem">
    <div class="icon"><?= svgIcon('clipboard', 48) ?></div>
    <h3>No completed jobs yet</h3>
    <p>Accept and complete bookings to see your work history here.</p>
  </div>
  <?php else: ?>
  <table class="table-adaptive-cards worker-reports-table">
    <thead>
      <tr>
        <th>#</th>
        <th>Service</th>
        <th>Customer</th>
        <th>Estimated / Agreed price</th>
        <th>Cash Payment</th>
        <th>Date Completed</th>
        <th>Address</th>
        <th>Rating</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($completedJobs as $b):
        $bPay = $completedJobPayments[(int)$b['id']] ?? null;
      ?>
      <tr>
        <td data-label="#">#<?= $b['id'] ?></td>
        <td data-label="Service">
          <div style="display:flex;align-items:center;gap:.5rem">
            <span><?= getCategoryIconSvg($b['cat_icon'] ?? $b['cat_name'], 18) ?></span>
            <span style="font-weight:600"><?= e($b['cat_name']) ?></span>
          </div>
        </td>
        <td data-label="Customer"><a class="worker-customer-profile-link" href="<?= e(BASE_URL) ?>/worker/customer_profile.php?customer_id=<?= (int)$b['customer_id'] ?>"><?= e($b['customer_name']) ?></a></td>
        <td data-label="Estimated / Agreed price" class="payment-money">
          <?php if (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
            <?= (float)($b['estimated_labor_cost'] ?? 0) > 0 ? 'Agreed ₱' . number_format((float)$b['estimated_labor_cost'], 2) : '—' ?>
          <?php else: ?>
            <?= $b['legacy_estimated_labor_cost'] !== null ? 'Est. ₱' . number_format((float)$b['legacy_estimated_labor_cost'], 2) : '—' ?>
          <?php endif; ?>
        </td>
        <td data-label="Cash Payment">
          <div style="display:flex;flex-direction:column;gap:.25rem;align-items:flex-start;">
            <?= paymentStatusBadge($bPay['status'] ?? null) ?>
            <?php if ($bPay && $bPay['reported_amount'] !== null): ?>
              <span class="payment-money" style="font-size:.82rem;font-weight:700;color:var(--text-primary);">
                <?= $bPay['status'] === 'confirmed' ? 'Confirmed: ' : 'Reported: ' ?>₱<?= number_format((float)($bPay['status'] === 'confirmed' ? $bPay['confirmed_amount'] : $bPay['reported_amount']), 2) ?>
              </span>
            <?php endif; ?>
          </div>
        </td>
        <td data-label="Date Completed" style="color:var(--text-muted);"><?= date('M d, Y', strtotime($b['updated_at'])) ?></td>
        <td data-label="Address" title="<?= e($b['address']) ?>">
          <?= e($b['address']) ?>
        </td>
        <td data-label="Rating">
          <?php if ($b['rating']): ?>
          <span style="display:inline-flex;align-items:center;">
            <?= renderStarRating((int)$b['rating'], 5, 14) ?>
          </span>
          <?php else: ?>
          <span style="color:var(--text-muted);font-size:.75rem">No review</span>
          <?php endif; ?>
        </td>
        <td data-label="Actions">
          <div style="display:flex;align-items:center;gap:.4rem;flex-wrap:wrap;">
            <?php
              if (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote' && BookingPricing::specificQuoteEnabled($pdo) && SpecificQuoteReviewService::schemaReady($pdo)) {
                $wElig = SpecificQuoteReviewService::eligibilityForBooking($pdo, (int)$b['id']);
                if ($wElig['eligible']) {
                  $wRevState = SpecificQuoteReviewService::visibleForParticipant($pdo, (int)$b['id'], 'worker', (int)$user['id']);
                  $wRevLabel = $wRevState['can_submit'] ? 'Rate & Review' : ($wRevState['can_edit'] ? 'Edit Pending Review' : 'View Reviews');
                  echo '<a href="' . BASE_URL . '/worker/dashboard.php?booking_id=' . (int)$b['id'] . '" class="btn btn-sm ' . (($wRevState['can_submit'] || $wRevState['can_edit']) ? 'btn-primary' : 'btn-outline') . '">' . e($wRevLabel) . '</a>';
                }
              } else {
                if (($b['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly' && $reviewRolesReady) {
                  if (!empty($b['worker_review_id'])) {
                    echo '<span class="badge badge-success">You reviewed customer</span>';
                  } else {
                    echo '<details class="worker-customer-review-form"><summary class="btn btn-success btn-sm">Rate customer</summary>';
                    echo '<form method="POST" action="' . e(BASE_URL . '/worker/reports.php#completed-jobs') . '" class="worker-customer-review-form__body">';
                    echo '<input type="hidden" name="csrf_token" value="' . e(csrf()) . '"><input type="hidden" name="action" value="submit_legacy_customer_review"><input type="hidden" name="booking_id" value="' . (int)$b['id'] . '">';
                    echo '<fieldset class="worker-review-rating"><legend>Customer rating</legend><p class="form-text">How was your experience working with this customer?</p><div class="star-row">';
                    for ($ratingChoice = 1; $ratingChoice <= 5; $ratingChoice++) {
                      echo '<label class="star-label" title="' . $ratingChoice . ' out of 5 stars"><input type="radio" name="rating" value="' . $ratingChoice . '" aria-label="' . $ratingChoice . ' out of 5 stars" required><span aria-hidden="true">' . svgIcon('star', 20) . '</span></label>';
                    }
                    echo '</div></fieldset>';
                    echo '<label>Feedback <span class="worker-review-optional">Optional</span><textarea name="comment" class="form-control" maxlength="2000" rows="3" placeholder="Share useful feedback about the customer."></textarea></label>';
                    echo '<button type="submit" class="btn btn-success btn-sm">Submit Review</button></form></details>';
                  }
                }
              }
              if (($b['booking_model'] ?? 'legacy_hourly') !== 'specific_quote' && $paymentInstalled) {
                $bModalBooking = $b + ['status' => 'completed'];
                $bBtnLabel = !$bPay
                  ? 'Record Cash Payment'
                  : (in_array($bPay['status'], ['confirmed', 'disputed'], true) ? 'View Cash' : 'Update Cash');
                renderWorkerPaymentModal($pdo, $bModalBooking, $bPay, '/worker/reports.php?page=' . $page . '#completed-jobs', $bBtnLabel, $bPay ? 'btn btn-sm btn-outline' : 'btn btn-sm btn-primary');
              }
            ?>
            <button type="button" onclick="fileComplaint(<?= (int)$b['id'] ?>, '<?= e(addslashes($b['cat_name'])) ?>', <?= (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote') ? 'true' : 'false' ?>)" class="btn btn-sm btn-ghost worker-report-btn" title="Report Dispute / Customer Issue">
              <?= svgIcon('alert', 12) ?> Report
            </button>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<!-- Pagination -->
<?php if ($totalPages > 1): ?>
<div style="display:flex;gap:.5rem;justify-content:center;margin-bottom:1.5rem">
  <?php for ($i = 1; $i <= $totalPages; $i++): ?>
  <a href="?page=<?= $i ?>" class="btn btn-sm <?= $i===$page ? 'btn-primary' : 'btn-ghost' ?>"><?= $i ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<?php if ($paymentInstalled): ?>
<!-- ── Complete Cash Earnings History ────────────────────── -->
<div id="earnings-history" role="tabpanel" data-tab-group="worker-reports" hidden class="table-wrapper" style="margin-bottom:1.5rem;scroll-margin-top:20px;">
  <div class="table-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.75rem;">
    <h3 style="display:flex;align-items:center;gap:6px;margin:0;"><?= svgIcon('money', 20) ?> Cash Earnings History <span class="badge badge-neutral"><?= $earningsTotalCount ?></span></h3>
    <div style="display:flex;gap:.4rem;flex-wrap:wrap;">
      <?php foreach ([
        'all' => 'All',
        'confirmed' => 'Mutually Acknowledged',
        'pending_customer' => 'Awaiting Customer',
        'not_received' => 'Not Yet Received',
        'disputed' => 'Disputed',
      ] as $fKey => $fLabel): ?>
      <a href="?<?= e(http_build_query(['page' => $page, 'payment_status' => $fKey])) ?>#earnings-history"
         class="btn btn-sm <?= $earningsStatusFilter === $fKey ? 'btn-primary' : 'btn-ghost' ?>">
        <?= e($fLabel) ?>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
  <?php if (empty($earningsHistoryRows)): ?>
  <div class="empty-state" style="padding:2.5rem">
    <div class="icon"><?= svgIcon('money', 40) ?></div>
    <h3>No cash payment records found</h3>
    <p>Record cash received on any completed booking above. Confirmed payments appear in your earnings history.</p>
  </div>
  <?php else: ?>
  <table class="table-adaptive-cards worker-reports-table">
    <thead>
      <tr>
        <th>Booking</th>
        <th>Service</th>
        <th>Customer</th>
        <th>Estimated / Agreed price</th>
        <th>Cash Amount</th>
        <th>Status</th>
        <th>Recorded / Confirmed</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($earningsHistoryRows as $er):
        $erBooking = [
          'id' => (int)$er['booking_id'],
          'status' => 'completed',
          'service_name' => $er['service_name'],
          'customer_name' => $er['customer_name'],
          'estimated_labor_cost' => $er['estimated_labor_cost'],
        ];
      ?>
      <tr>
        <td data-label="Booking">#<?= (int)$er['booking_id'] ?></td>
        <td data-label="Service">
          <div style="display:flex;align-items:center;gap:.5rem">
            <span><?= getCategoryIconSvg($er['service_icon'] ?? $er['service_name'], 18) ?></span>
            <span style="font-weight:600"><?= e($er['service_name']) ?></span>
          </div>
        </td>
        <td data-label="Customer"><?= e($er['customer_name']) ?></td>
        <td data-label="Estimated price" class="payment-money">
          <?= $er['estimated_labor_cost'] !== null ? 'Est. ₱' . number_format((float)$er['estimated_labor_cost'], 2) : '—' ?>
        </td>
        <td data-label="Cash Amount" class="payment-money" style="font-weight:700;">
          <?php if ($er['status'] === 'confirmed' && $er['confirmed_amount'] !== null): ?>
            ₱<?= number_format((float)$er['confirmed_amount'], 2) ?>
          <?php elseif ($er['reported_amount'] !== null): ?>
            ₱<?= number_format((float)$er['reported_amount'], 2) ?>
          <?php else: ?>
            <span style="color:var(--text-muted);font-weight:500;">Not received</span>
          <?php endif; ?>
        </td>
        <td data-label="Status">
          <?= paymentStatusBadge($er['status']) ?>
          <?php if ($er['status'] === 'disputed' && !empty($er['complaint_id'])): ?>
            <div style="font-size:.75rem;color:var(--text-muted);margin-top:.2rem;">Dispute #<?= (int)$er['complaint_id'] ?> (<?= e(ucwords(str_replace('_', ' ', (string)($er['complaint_status'] ?? 'open')))) ?>)</div>
          <?php endif; ?>
        </td>
        <td data-label="Recorded / Confirmed" style="font-size:.82rem;color:var(--text-muted);">
          <div>Submitted <?= e(date('M d, Y g:i A', strtotime((string)$er['worker_submitted_at']))) ?></div>
          <?php if (!empty($er['customer_responded_at'])): ?>
            <div>Customer responded <?= e(date('M d, Y g:i A', strtotime((string)$er['customer_responded_at']))) ?></div>
          <?php endif; ?>
        </td>
        <td data-label="Actions">
          <?php
            $erLabel = in_array($er['status'], ['confirmed', 'disputed'], true) ? 'View Record' : 'Update Cash';
            renderWorkerPaymentModal($pdo, $erBooking, $er, '/worker/reports.php?' . http_build_query(['page' => $page, 'epage' => $earningsPage, 'payment_status' => $earningsStatusFilter]) . '#earnings-history', $erLabel, 'btn btn-sm btn-outline');
          ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($earningsTotalPages > 1): ?>
  <div style="display:flex;gap:.5rem;justify-content:center;padding:1rem;">
    <?php for ($ei = 1; $ei <= $earningsTotalPages; $ei++): ?>
    <a href="?<?= e(http_build_query(['page' => $page, 'epage' => $ei, 'payment_status' => $earningsStatusFilter])) ?>#earnings-history"
       class="btn btn-sm <?= $ei === $earningsPage ? 'btn-primary' : 'btn-ghost' ?>"><?= $ei ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- ── Customer Reviews & Feedback ─────────────────────────── -->
<div class="card" id="reviews" role="tabpanel" data-tab-group="worker-reports" hidden style="scroll-margin-top:20px;">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;margin-bottom:1.25rem;">
    <h3 style="margin:0;display:flex;align-items:center;gap:8px;">
      <?= svgIcon('message', 20) ?> Customer Reviews & Feedback
      <span class="badge badge-neutral"><?= count($reviews) ?></span>
    </h3>
    <span style="font-size:.875rem;color:var(--text-muted);">
      Overall Rating: <strong style="color:var(--color-warning);"><?= number_format($liveAvgRating, 1) ?> ★</strong>
    </span>
  </div>

  <?php if (empty($reviews)): ?>
  <div class="empty-state" style="padding:2.5rem;text-align:center;">
    <div class="icon" style="color:var(--color-warning);"><?= svgIcon('star', 48) ?></div>
    <h3>No reviews yet</h3>
    <p style="color:var(--text-muted);margin:0;">Complete jobs to start receiving customer feedback.</p>
  </div>
  <?php else: ?>
  <div class="worker-reviews-list">
    <?php foreach ($reviews as $r): ?>
    <div class="worker-review-item">
      <div class="worker-review-header">
        <div class="worker-review-customer">
          <div class="worker-review-avatar">
            <?= strtoupper(substr($r['customer_name'] ?? 'C', 0, 1)) ?>
          </div>
          <div>
            <div style="font-weight:700;font-size:.95rem;color:var(--text-primary);"><?= e($r['customer_name']) ?></div>
            <div style="font-size:.75rem;color:var(--text-muted);display:flex;align-items:center;gap:4px;margin-top:2px;">
              <?= getCategoryIconSvg($r['cat_icon'] ?? $r['cat_name'], 14) ?> <?= e($r['cat_name']) ?> · <?= date('M d, Y', strtotime($r['created_at'])) ?>
            </div>
          </div>
        </div>

        <div class="worker-review-meta">
          <span style="display:inline-flex;align-items:center;">
            <?= renderStarRating((int)$r['rating'], 5, 15) ?>
          </span>
          <button type="button" class="btn btn-sm btn-ghost report-review" data-review-id="<?= (int)$r['id'] ?>" style="color:var(--text-muted);padding:2px 8px;" title="Report abusive review to admin">
            Report
          </button>
        </div>
      </div>

      <!-- Sub-ratings -->
      <div class="worker-subratings-strip">
        <div class="worker-subrating-pill">
          <strong style="color:var(--text-primary);">Punctuality:</strong>
          <?= !empty($r['punctuality_rating']) ? renderStarRating((int)$r['punctuality_rating'], 5, 12) . ' (' . (int)$r['punctuality_rating'] . '/5)' : '—' ?>
        </div>
        <div class="worker-subrating-pill">
          <strong style="color:var(--text-primary);">Quality:</strong>
          <?= !empty($r['quality_rating']) ? renderStarRating((int)$r['quality_rating'], 5, 12) . ' (' . (int)$r['quality_rating'] . '/5)' : '—' ?>
        </div>
        <div class="worker-subrating-pill">
          <strong style="color:var(--text-primary);">Communication:</strong>
          <?= !empty($r['communication_rating']) ? renderStarRating((int)$r['communication_rating'], 5, 12) . ' (' . (int)$r['communication_rating'] . '/5)' : '—' ?>
        </div>
      </div>

      <!-- Written comment -->
      <div class="worker-review-comment">
        <?php if (!empty($r['comment'])): ?>
          <p style="margin:0;line-height:1.6;font-style:italic;color:var(--text-secondary);">
            "<?= e($r['comment']) ?>"
          </p>
        <?php else: ?>
          <p style="font-size:.875rem;color:var(--text-muted);margin:0;font-style:italic;">
            No written review.
          </p>
        <?php endif; ?>
      </div>

      <!-- Worker Reply or Reply Form -->
      <?php if (!empty($r['worker_reply'])): ?>
        <div class="worker-reply-bubble">
          <div class="worker-reply-header">
            <div class="worker-reply-author">Your Response</div>
            <?php if (!empty($r['worker_replied_at'])): ?>
              <span class="worker-reply-date"><?= date('M d, Y', strtotime($r['worker_replied_at'])) ?></span>
            <?php endif; ?>
          </div>
          <div class="worker-reply-text"><?= e($r['worker_reply']) ?></div>
        </div>
      <?php else: ?>
        <div class="worker-reply-form-wrap">
          <details style="font-size:.875rem;">
            <summary style="cursor:pointer;color:var(--color-primary);font-weight:600;display:inline-flex;align-items:center;gap:4px;">
              <?= svgIcon('message', 14) ?> Reply to this review
            </summary>
            <form method="POST" action="" data-loading style="margin-top:.75rem;">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="action" value="reply_review">
              <input type="hidden" name="review_id" value="<?= (int)$r['id'] ?>">
              <textarea name="worker_reply" class="form-control" rows="3" placeholder="Write a professional, public response…" required maxlength="2000" style="font-size:.875rem;"></textarea>
              <div style="margin-top:.5rem;display:flex;justify-content:flex-end;">
                <button type="submit" class="btn btn-primary btn-sm">Post Reply</button>
              </div>
            </form>
          </details>
        </div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<script type="application/json" id="workerReportChartData"><?= json_encode([
  'labels' => array_column($monthlyJobs, 'label'),
  'jobs' => array_map(fn($r) => (int)$r['jobs'], $monthlyJobs),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
