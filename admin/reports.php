<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();

$today = new DateTimeImmutable('today');
$defaultFrom = $today->modify('first day of this month')->modify('-5 months')->format('Y-m-d');
$from = is_string($_GET['from'] ?? null) && $_GET['from'] !== '' ? $_GET['from'] : $defaultFrom;
$to = is_string($_GET['to'] ?? null) && $_GET['to'] !== '' ? $_GET['to'] : $today->format('Y-m-d');
$isValidDate = static function (string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && $date->format('Y-m-d') === $value
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0));
};
if (!$isValidDate($from) || !$isValidDate($to) || $from > $to) {
    http_response_code(400);
    exit('Choose a valid date range where the start date is on or before the end date.');
}

$rangeStart = $from . ' 00:00:00';
$rangeEnd = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00');
$statsQuery = $pdo->prepare("SELECT COUNT(*) AS total,
    SUM(status='completed') AS completed,
    SUM(status IN ('pending','quotation_pending')) AS pending,
    SUM(status IN ('arrived','in_progress')) AS active
    FROM bookings WHERE created_at>=? AND created_at<?");
$statsQuery->execute([$rangeStart, $rangeEnd]);
$stats = $statsQuery->fetch(PDO::FETCH_ASSOC) ?: ['total'=>0,'completed'=>0,'pending'=>0,'active'=>0];

$monthlyQuery = $pdo->prepare("SELECT DATE_FORMAT(created_at,'%Y-%m') AS month, COUNT(*) AS total,
    SUM(status='completed') AS completed FROM bookings
    WHERE created_at>=? AND created_at<?
    GROUP BY DATE_FORMAT(created_at,'%Y-%m') ORDER BY month");
$monthlyQuery->execute([$rangeStart, $rangeEnd]);
$monthRows = [];
foreach ($monthlyQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $monthRows[$row['month']] = $row;
}
$months = [];
$monthCursor = new DateTimeImmutable(substr($from, 0, 7) . '-01');
$lastMonth = new DateTimeImmutable(substr($to, 0, 7) . '-01');
for (; $monthCursor <= $lastMonth; $monthCursor = $monthCursor->modify('+1 month')) {
    $key = $monthCursor->format('Y-m');
    $months[] = [
        'label' => $monthCursor->format('M Y'),
        'total' => (int)($monthRows[$key]['total'] ?? 0),
        'completed' => (int)($monthRows[$key]['completed'] ?? 0),
    ];
}
$maxMonth = max(1, ...array_column($months, 'total'));

$servicesQuery = $pdo->prepare("SELECT name, COUNT(*) AS total FROM (
    SELECT c.name FROM bookings b JOIN categories c ON c.id=b.category_id
      WHERE b.status='completed' AND b.booking_model='legacy_hourly' AND b.created_at>=? AND b.created_at<?
    UNION ALL
    SELECT bqs.service_name_snapshot AS name FROM bookings b
      JOIN booking_quotation_services bqs ON bqs.quotation_id=b.accepted_quotation_id
      WHERE b.status='completed' AND b.booking_model='specific_quote' AND b.created_at>=? AND b.created_at<?
  ) completed_services GROUP BY name ORDER BY total DESC,name LIMIT 8");
$servicesQuery->execute([$rangeStart, $rangeEnd, $rangeStart, $rangeEnd]);
$services = $servicesQuery->fetchAll(PDO::FETCH_ASSOC);

$auditQuery = $pdo->prepare("SELECT a.action,a.target_type,a.target_id,a.reason,a.created_at,u.name AS admin_name
    FROM admin_audit_log a JOIN users u ON u.id=a.admin_id
    WHERE a.created_at>=? AND a.created_at<?
    ORDER BY a.created_at DESC");
$auditQuery->execute([$rangeStart, $rangeEnd]);
$audit = $auditQuery->fetchAll(PDO::FETCH_ASSOC);

$rangeLabel = date('M j, Y', strtotime($from)) . ' to ' . date('M j, Y', strtotime($to));
$dataSources = 'Bookings by bookings.created_at; completed specific-quote services by booking created_at; admin actions by admin_audit_log.created_at.';

$visibleAudit = array_slice($audit, 0, 12);
$pageTitle = 'Reports & Audit';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header"><div><h1>Reports &amp; Audit</h1><p>Operational booking activity and recorded administrator decisions.</p></div></div>
<div class="admin-workspace">
  <section class="admin-panel admin-report-toolbar" style="margin-bottom:1rem;">
    <form method="GET" style="display:flex;align-items:end;gap:.75rem;flex-wrap:wrap;margin:0;">
      <label for="report-from">From
        <input id="report-from" class="form-control" type="date" name="from" value="<?= e($from) ?>" required>
      </label>
      <label for="report-to">To
        <input id="report-to" class="form-control" type="date" name="to" value="<?= e($to) ?>" required>
      </label>
      <button class="btn btn-primary" type="submit">Apply range</button>
    </form>
  </section>
  <p class="admin-report-caption">Date range: <strong><?= e($rangeLabel) ?></strong>. Data sources: <?= e($dataSources) ?> The page shows the 12 most recent matching audit entries.</p>
  <div class="admin-metric-strip">
    <a class="admin-metric" href="<?= BASE_URL ?>/admin/bookings.php"><span>Total bookings</span><strong><?= number_format((int)$stats['total']) ?></strong></a>
    <a class="admin-metric" href="<?= BASE_URL ?>/admin/bookings.php?status=completed"><span>Completed jobs</span><strong><?= number_format((int)$stats['completed']) ?></strong></a>
    <a class="admin-metric" href="<?= BASE_URL ?>/admin/bookings.php?status=pending"><span>Pending bookings</span><strong><?= number_format((int)$stats['pending']) ?></strong></a>
    <a class="admin-metric" href="<?= BASE_URL ?>/admin/bookings.php?status=in_progress"><span>Active jobs</span><strong><?= number_format((int)$stats['active']) ?></strong></a>
  </div>
  <div class="admin-report-grid">
    <section class="admin-panel"><h2>Bookings by month</h2><p class="admin-report-caption">Bookings created within the selected date range.</p>
      <?php if (!$months): ?><p class="admin-empty">No months in this range.</p><?php else: ?>
      <div class="admin-bars" role="img" aria-label="Monthly booking counts">
      <?php foreach ($months as $month): ?><div class="admin-bar-row"><span><?= e($month['label']) ?></span><div class="admin-bar-track"><span style="width:<?= round($month['total']/$maxMonth*100) ?>%"></span></div><strong><?= number_format($month['total']) ?></strong></div><?php endforeach; ?>
      </div><?php endif; ?>
    </section>
    <section class="admin-panel"><h2>Completed services</h2><p class="admin-report-caption">Top services among completed bookings created within the selected range.</p>
      <?php if (!$services): ?><p class="admin-empty">No completed services recorded in this range.</p><?php else: ?><div class="admin-service-list"><?php foreach ($services as $service): ?><div><span><?= e($service['name']) ?></span><strong><?= number_format((int)$service['total']) ?></strong></div><?php endforeach; ?></div><?php endif; ?>
    </section>
  </div>
  <section class="admin-panel"><div class="admin-workspace-head"><div><h2>System audit</h2><p>Recent administrator actions in the selected date range, with recorded target and rationale.</p></div></div>
    <div class="admin-table-scroll"><table class="table"><thead><tr><th>When</th><th>Administrator</th><th>Action</th><th>Target</th><th>Reason</th></tr></thead><tbody>
      <?php if (!$visibleAudit): ?><tr><td colspan="5" class="admin-empty">No administrator actions recorded in this range.</td></tr><?php endif; ?>
      <?php foreach ($visibleAudit as $item): ?><tr><td><?= e(date('M j, Y g:i A',strtotime($item['created_at']))) ?></td><td><?= e($item['admin_name']) ?></td><td><code><?= e($item['action']) ?></code></td><td><?= e($item['target_type']) ?> #<?= (int)$item['target_id'] ?></td><td><?= e((string)$item['reason']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
  </section>
  <p class="admin-report-caption">Worker discovery continues to use the established DSS rating, proximity, and availability weights. These reports do not change ranking or booking decisions.</p>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
