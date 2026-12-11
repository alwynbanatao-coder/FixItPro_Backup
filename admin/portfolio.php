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
      AND TABLE_NAME IN ('portfolio_images', 'worker_services', 'categories')
")->fetchAll(PDO::FETCH_ASSOC);
$schema = [];
foreach ($schemaRows as $column) {
    $schema[$column['TABLE_NAME']][$column['COLUMN_NAME']] = true;
}

$requiredPortfolioColumns = ['id', 'worker_id', 'file_path', 'caption', 'status', 'admin_notes', 'reviewed_by', 'reviewed_at', 'created_at'];
$portfolioSchemaReady = true;
foreach ($requiredPortfolioColumns as $column) {
    if (!isset($schema['portfolio_images'][$column])) {
        $portfolioSchemaReady = false;
        break;
    }
}
$categoryContextReady = isset(
    $schema['worker_services']['worker_id'],
    $schema['worker_services']['category_id'],
    $schema['categories']['id'],
    $schema['categories']['name']
);
$adminId = (int)($_SESSION['user_id'] ?? 0);

$search = substr(trim((string)($_GET['q'] ?? '')), 0, 120);
$statusFilter = (string)($_GET['status'] ?? 'all');
$allowedStatuses = ['all', 'pending', 'approved', 'rejected', 'archived'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = 'all';
}
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 18;
$totalCount = 0;
$totalPages = 1;
$portfolioItems = [];
$summary = ['total' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0, 'archived' => 0];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $itemId = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $action = (string)($_POST['action'] ?? '');
    $notes = trim((string)($_POST['admin_notes'] ?? ''));
    $returnStatus = (string)($_POST['return_status'] ?? 'all');
    $returnSearch = substr(trim((string)($_POST['return_q'] ?? '')), 0, 120);
    $returnPage = max(1, (int)($_POST['return_page'] ?? 1));

    try {
        if (!$portfolioSchemaReady) {
            throw new DomainException('Portfolio moderation is unavailable because required moderation fields are missing from the database.');
        }
        if (!$itemId || !in_array($action, ['approve', 'hide', 'archive'], true) || strlen($notes) > 1000) {
            throw new DomainException('Choose a valid portfolio action and keep the note under 1,000 characters.');
        }
        if (in_array($action, ['hide', 'archive'], true) && $notes === '') {
            throw new DomainException('Add a reason before hiding or archiving a portfolio item.');
        }

        $statusForAction = [
            'approve' => ['approved', 'portfolio.approved', 'Portfolio sample approved', 'Your portfolio sample was approved and is now visible to customers.'],
            'hide' => ['rejected', 'portfolio.rejected', 'Portfolio sample hidden', 'Your portfolio sample was hidden from public display. Review the administrator note for details.'],
            'archive' => ['archived', 'portfolio.archived', 'Portfolio sample archived', 'Your portfolio sample was archived by an administrator. The uploaded file and record were retained.'],
        ];
        [$newStatus, $auditAction, $noticeTitle, $noticeMessage] = $statusForAction[$action];

        $pdo->beginTransaction();
        $itemQuery = $pdo->prepare("
            SELECT id, worker_id, status, admin_notes, reviewed_by, reviewed_at, caption
            FROM portfolio_images
            WHERE id = ?
            FOR UPDATE
        ");
        $itemQuery->execute([$itemId]);
        $item = $itemQuery->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            throw new DomainException('This portfolio item is unavailable.');
        }
        $workerQuery = $pdo->prepare('
            SELECT u.id AS user_id, u.name AS worker_name
            FROM worker_profiles wp
            JOIN users u ON u.id = wp.user_id
            WHERE wp.id = ?
        ');
        $workerQuery->execute([(int)$item['worker_id']]);
        $worker = $workerQuery->fetch(PDO::FETCH_ASSOC);
        if (!$worker) {
            throw new DomainException('The worker profile for this portfolio item is unavailable.');
        }
        $item['user_id'] = (int)$worker['user_id'];
        $item['worker_name'] = $worker['worker_name'];
        if ($item['status'] === $newStatus) {
            throw new DomainException('This portfolio item already has that status.');
        }

        $savedNotes = $notes !== '' ? $notes : null;
        $update = $pdo->prepare('
            UPDATE portfolio_images
            SET status = ?, admin_notes = ?, reviewed_by = ?, reviewed_at = NOW()
            WHERE id = ? AND status = ?
        ');
        $update->execute([$newStatus, $savedNotes, $adminId, $itemId, $item['status']]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('The portfolio item changed while it was being moderated.');
        }

        recordAdminAudit(
            $pdo,
            $adminId,
            $auditAction,
            'portfolio_image',
            (int)$itemId,
            $notes !== '' ? $notes : null,
            ['status' => $item['status'], 'admin_notes' => $item['admin_notes'], 'reviewed_by' => $item['reviewed_by']],
            ['status' => $newStatus, 'admin_notes' => $savedNotes, 'reviewed_by' => $adminId]
        );
        $pdo->prepare('INSERT INTO notifications(user_id, title, message, type) VALUES (?, ?, ?, ?)')
            ->execute([(int)$item['user_id'], $noticeTitle, $noticeMessage . ($notes !== '' ? ' Note: ' . $notes : ''), 'portfolio']);
        $pdo->commit();
        flash('success', 'Portfolio item for ' . $item['worker_name'] . ' updated to ' . $newStatus . '.');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof DomainException) {
            flash('error', $exception->getMessage());
        } else {
            error_log('Portfolio moderation failed: ' . $exception->getMessage());
            flash('error', 'Unable to update this portfolio item. No moderation changes were saved.');
        }
    }

    redirect('/admin/portfolio.php?' . http_build_query([
        'status' => in_array($returnStatus, $allowedStatuses, true) ? $returnStatus : 'all',
        'q' => $returnSearch,
        'page' => $returnPage,
    ]));
}

if ($portfolioSchemaReady) {
    $summary = $pdo->query("
        SELECT COUNT(*) AS total,
               COALESCE(SUM(status = 'pending'), 0) AS pending,
               COALESCE(SUM(status = 'approved'), 0) AS approved,
               COALESCE(SUM(status = 'rejected'), 0) AS rejected,
               COALESCE(SUM(status = 'archived'), 0) AS archived
        FROM portfolio_images
    ")->fetch(PDO::FETCH_ASSOC) ?: $summary;

    $categoryJoin = $categoryContextReady
        ? "LEFT JOIN (
               SELECT ws.worker_id, GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR ', ') AS worker_categories
               FROM worker_services ws
               JOIN categories c ON c.id = ws.category_id
               GROUP BY ws.worker_id
           ) category_context ON category_context.worker_id = p.worker_id"
        : '';
    $conditions = [];
    $params = [];
    if ($statusFilter !== 'all') {
        $conditions[] = 'p.status = ?';
        $params[] = $statusFilter;
    }
    if ($search !== '') {
        $searchLike = '%' . $search . '%';
        $categorySearch = $categoryContextReady ? " OR COALESCE(category_context.worker_categories, '') LIKE ?" : '';
        $conditions[] = "(u.name LIKE ? OR u.email LIKE ? OR COALESCE(p.caption, '') LIKE ?{$categorySearch})";
        array_push($params, $searchLike, $searchLike, $searchLike);
        if ($categoryContextReady) {
            $params[] = $searchLike;
        }
    }
    $whereSql = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
    $countQuery = $pdo->prepare("
        SELECT COUNT(*)
        FROM portfolio_images p
        JOIN worker_profiles wp ON wp.id = p.worker_id
        JOIN users u ON u.id = wp.user_id
        {$categoryJoin}
        {$whereSql}
    ");
    $countQuery->execute($params);
    $totalCount = (int)$countQuery->fetchColumn();
    $totalPages = max(1, (int)ceil($totalCount / $limit));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $limit;
    $categoriesSelect = $categoryContextReady ? 'category_context.worker_categories' : 'NULL';
    $itemsQuery = $pdo->prepare("
        SELECT p.id, p.file_path, p.caption, p.status, p.admin_notes, p.created_at, p.reviewed_at,
               u.id AS user_id, u.name AS worker_name,
               {$categoriesSelect} AS worker_categories
        FROM portfolio_images p
        JOIN worker_profiles wp ON wp.id = p.worker_id
        JOIN users u ON u.id = wp.user_id
        {$categoryJoin}
        {$whereSql}
        ORDER BY (p.status = 'pending') DESC, p.created_at DESC, p.id DESC
        LIMIT {$limit} OFFSET {$offset}
    ");
    $itemsQuery->execute($params);
    $portfolioItems = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
}

$pageTitle = 'Portfolio Moderation';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1><?= svgIcon('image', 28, 'icon-md') ?> Portfolio Moderation</h1>
    <p>Review worker work samples before they appear publicly. “Remove” archives the record and keeps its file for audit history.</p>
  </div>
</div>

<?php adminSectionNav('portfolio'); ?>

<?php $errorFlash = getFlash('error'); if ($errorFlash): ?><div class="alert alert-danger alert-persistent" role="alert" aria-live="polite"><?= e($errorFlash) ?></div><?php endif; ?>
<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>
<?php if (!$portfolioSchemaReady): ?><div class="alert alert-warning" role="status">Portfolio moderation is unavailable because required database fields are missing. No schema changes were made.</div><?php endif; ?>

<div class="admin-metric-strip" aria-label="Portfolio summary">
  <a data-async-tab class="admin-metric" href="<?= BASE_URL ?>/admin/portfolio.php?status=all"><span>Total work samples</span><strong><?= number_format((int)$summary['total']) ?></strong></a>
  <a data-async-tab class="admin-metric" href="<?= BASE_URL ?>/admin/portfolio.php?status=pending"><span>Awaiting review</span><strong><?= number_format((int)$summary['pending']) ?></strong></a>
  <a data-async-tab class="admin-metric" href="<?= BASE_URL ?>/admin/portfolio.php?status=approved"><span>Public</span><strong><?= number_format((int)$summary['approved']) ?></strong></a>
  <a data-async-tab class="admin-metric" href="<?= BASE_URL ?>/admin/portfolio.php?status=rejected"><span>Hidden / flagged</span><strong><?= number_format((int)$summary['rejected']) ?></strong></a>
</div>

<section class="admin-panel" aria-labelledby="portfolio-queue-title">
  <div class="admin-workspace-head">
    <div><h2 id="portfolio-queue-title">Worker work samples</h2><p>Previews use the access-checked document route. Category names are the worker’s service categories; portfolio items do not store a category.</p></div>
  </div>
  <form method="GET" class="admin-filterbar" style="margin:1rem 0">
    <label>Search workers or captions
      <input class="form-control" type="search" name="q" maxlength="120" value="<?= e($search) ?>" placeholder="Worker, email, caption, service category">
    </label>
    <label>Status
      <select class="form-control" name="status">
        <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All items</option>
        <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
        <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Approved / public</option>
        <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Hidden / flagged</option>
        <option value="archived" <?= $statusFilter === 'archived' ? 'selected' : '' ?>>Archived</option>
      </select>
    </label>
    <button class="btn btn-primary btn-sm" type="submit">Apply filters</button>
    <a class="btn btn-ghost btn-sm" href="<?= BASE_URL ?>/admin/portfolio.php">Clear</a>
  </form>

  <p class="admin-report-caption"><?= number_format($totalCount) ?> item<?= $totalCount === 1 ? '' : 's' ?><?= $statusFilter !== 'all' || $search !== '' ? ' match these filters' : '' ?>.</p>
  <?php if (!$portfolioItems): ?>
    <div class="admin-empty">No portfolio items match these filters.</div>
  <?php else: ?>
    <div class="admin-portfolio-grid">
      <?php foreach ($portfolioItems as $item): ?>
        <?php
          $statusLabel = [
              'pending' => 'Pending review',
              'approved' => 'Approved · public',
              'rejected' => 'Hidden / flagged',
              'archived' => 'Archived',
          ][$item['status']] ?? ucfirst((string)$item['status']);
          $statusClass = [
              'pending' => 'badge-warning',
              'approved' => 'badge-success',
              'rejected' => 'badge-danger',
              'archived' => 'badge-neutral',
          ][$item['status']] ?? 'badge-neutral';
        ?>
        <article class="admin-portfolio-card">
          <div class="admin-portfolio-preview">
            <img src="<?= BASE_URL ?>/api/serve_document.php?type=portfolio&amp;id=<?= (int)$item['id'] ?>" alt="<?= e(trim((string)$item['caption']) !== '' ? $item['caption'] : 'Worker portfolio work sample') ?>" loading="lazy">
          </div>
          <div class="admin-portfolio-content">
            <div class="admin-portfolio-heading">
              <h3><?= e(trim((string)$item['caption']) !== '' ? $item['caption'] : 'Untitled work sample') ?></h3>
              <span class="badge <?= $statusClass ?>"><?= e($statusLabel) ?></span>
            </div>
            <dl class="admin-portfolio-details">
              <div><dt>Worker</dt><dd><?= e($item['worker_name']) ?></dd></div>
              <div><dt>Service categories</dt><dd><?= e($item['worker_categories'] ?: 'No categories on record') ?></dd></div>
              <div><dt>Uploaded</dt><dd><?= e(date('M j, Y', strtotime((string)$item['created_at']))) ?></dd></div>
            </dl>
            <?php if (!empty($item['admin_notes'])): ?><p class="admin-portfolio-note"><strong>Latest admin note:</strong> <?= e($item['admin_notes']) ?></p><?php endif; ?>
            <form method="POST" class="admin-portfolio-actions">
              <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
              <input type="hidden" name="item_id" value="<?= (int)$item['id'] ?>">
              <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
              <input type="hidden" name="return_q" value="<?= e($search) ?>">
              <input type="hidden" name="return_page" value="<?= (int)$page ?>">
              <label for="portfolio-note-<?= (int)$item['id'] ?>">Admin note <span class="admin-portfolio-hint">(required to hide or archive)</span></label>
              <textarea class="form-control" id="portfolio-note-<?= (int)$item['id'] ?>" name="admin_notes" rows="3" maxlength="1000" placeholder="Reason for moderation; optional when approving"><?= e($item['admin_notes'] ?? '') ?></textarea>
              <div class="admin-portfolio-buttons">
                <?php if ($item['status'] !== 'approved'): ?><button class="btn btn-primary btn-sm" type="submit" name="action" value="approve" data-confirm="Approve or restore this work sample so it is visible to customers?">Approve</button><?php endif; ?>
                <?php if (!in_array($item['status'], ['rejected', 'archived'], true)): ?><button class="btn btn-outline btn-sm" type="submit" name="action" value="hide" data-confirm="Hide this work sample from public display?">Hide / flag</button><?php endif; ?>
                <?php if ($item['status'] !== 'archived'): ?><button class="btn btn-danger btn-sm" type="submit" name="action" value="archive" data-confirm="Archive this work sample? The file will be retained and can be restored later.">Remove (archive)</button><?php endif; ?>
              </div>
            </form>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($totalPages > 1): ?>
    <nav class="admin-pager" aria-label="Portfolio pages">
      <span>Page <?= $page ?> of <?= $totalPages ?></span>
      <div class="admin-pager-links">
        <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="?<?= e(http_build_query(['q' => $search, 'status' => $statusFilter, 'page' => $page - 1])) ?>">Previous</a><?php endif; ?>
        <?php if ($page < $totalPages): ?><a class="btn btn-ghost btn-sm" href="?<?= e(http_build_query(['q' => $search, 'status' => $statusFilter, 'page' => $page + 1])) ?>">Next</a><?php endif; ?>
      </div>
    </nav>
  <?php endif; ?>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>
