<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_enforcement.php';
require_once __DIR__ . '/../includes/classes/AdminAccountabilityReadModel.php';
require_once __DIR__ . '/../includes/classes/AdminAccountabilityService.php';
requireLogin(ROLE_ADMIN);

$pdo = getDB();
$readModel = new AdminAccountabilityReadModel($pdo);
$error = getFlash('error') ?: '';
$success = getFlash('success') ?: '';

$allowedReturnKeys = ['q', 'role', 'standing', 'open', 'page', 'user'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    try {
        $action = (string)($_POST['action'] ?? '');
        $targetUserId = (int)($_POST['target_user_id'] ?? 0);
        $bookingId = (int)($_POST['booking_id'] ?? 0);
        $reason = trim((string)($_POST['enforcement_reason'] ?? ''));
        $adminId = (int)$_SESSION['user_id'];

        if (in_array($action, ['suspend_account', 'restore_account', 'restrict_customer', 'lift_restriction', 'force_worker_offline', 'issue_warning'], true)) {
            if ($action === 'suspend_account') {
                $result = adminSuspendOrRestoreAccount($pdo, $adminId, $targetUserId, true, $reason);
                flash('success', "Account for {$result['name']} has been suspended.");
            } elseif ($action === 'restore_account') {
                if ($reason === '') {
                    throw new InvalidArgumentException('Provide a reason before restoring this account.');
                }
                $result = adminSuspendOrRestoreAccount($pdo, $adminId, $targetUserId, false, $reason);
                flash('success', "Account access for {$result['name']} has been restored.");
            } elseif ($action === 'restrict_customer') {
                $duration = (string)($_POST['restriction_days'] ?? '');
                if ($duration === 'custom') {
                    $rawUntil = trim((string)($_POST['restriction_until'] ?? ''));
                    $timezone = new DateTimeZone('Asia/Manila');
                    $until = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $rawUntil, $timezone);
                    if (!$until || $until->format('Y-m-d\TH:i') !== $rawUntil) {
                        throw new InvalidArgumentException('Choose a valid custom restriction expiry date and time.');
                    }
                    $result = adminRestrictCustomerBookingUntil($pdo, $adminId, $targetUserId, $until, $reason);
                    flash('success', "Customer {$result['name']} restricted until " . date('M j, Y g:i A', strtotime($result['booking_restricted_until'])) . '.');
                } else {
                    $days = filter_var($duration, FILTER_VALIDATE_INT);
                    if ($days === false) {
                        throw new InvalidArgumentException('Choose a valid restriction duration.');
                    }
                    $result = adminRestrictCustomerBooking($pdo, $adminId, $targetUserId, $days, $reason);
                    flash('success', "Customer {$result['name']} restricted from new bookings for {$result['days']} days.");
                }
            } elseif ($action === 'lift_restriction') {
                if ($reason === '') {
                    throw new InvalidArgumentException('Provide a reason before clearing this booking restriction.');
                }
                $result = adminLiftCustomerBookingRestriction($pdo, $adminId, $targetUserId, $reason);
                flash('success', "Booking restriction cleared for {$result['name']}.");
            } elseif ($action === 'force_worker_offline') {
                $result = adminForceWorkerOffline($pdo, $adminId, $targetUserId, $reason);
                flash('success', "Worker {$result['name']} was set offline.");
            } else {
                $result = adminIssueFormalWarning($pdo, $adminId, $targetUserId, $reason, null, $bookingId > 0 ? $bookingId : null);
                flash('success', "Formal warning sent to {$result['name']}.");
            }
        } elseif ($action === 'resolve_case') {
            (new AdminAccountabilityService($pdo))->resolveCase(
                (string)($_POST['source_table'] ?? ''),
                (int)($_POST['source_id'] ?? 0),
                (string)($_POST['decision'] ?? ''),
                (string)($_POST['resolution_notes'] ?? ''),
                $_POST['approved_amount'] ?? null
            );
            flash('success', 'Case decision recorded and audited.');
        } elseif ($action === 'resolve_cancellation_case') {
            (new AdminAccountabilityService($pdo))->resolveCancellationCase(
                (int)($_POST['case_id'] ?? 0),
                (string)($_POST['decision'] ?? ''),
                (string)($_POST['resolution_notes'] ?? '')
            );
            flash('success', 'Cancellation case decision recorded and audited.');
        } elseif ($action === 'resolve_specific_settlement') {
            (new AdminAccountabilityService($pdo))->resolveCase(
                'booking_settlements',
                (int)($_POST['settlement_id'] ?? 0),
                (string)($_POST['decision'] ?? 'resolved'),
                (string)($_POST['admin_notes'] ?? ''),
                $_POST['approved_amount'] ?? null
            );
            flash('success', 'Disputed cash settlement resolved.');
        } elseif ($action === '' && isset($_POST['incident_id'])) {
            $legacyDecision = (string)($_POST['decision'] ?? '');
            $mappedDecision = match ($legacyDecision) {
                'confirmed_qualifying' => 'upheld',
                'justified_excluded' => 'not_upheld',
                'dismissed' => 'dismissed',
                default => '',
            };
            (new AdminAccountabilityService($pdo))->resolveCase(
                'booking_accountability_incidents',
                (int)$_POST['incident_id'],
                $mappedDecision,
                (string)($_POST['admin_notes'] ?? '')
            );
            flash('success', 'Incident decision recorded and audited.');
        } else {
            throw new InvalidArgumentException('Choose a valid accountability action.');
        }
    } catch (Throwable $exception) {
        flash(
            'error',
            $exception instanceof DomainException || $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'The action could not be completed. Please refresh and try again.'
        );
    }

    parse_str((string)($_POST['return_query'] ?? ''), $returnParams);
    $returnParams = array_intersect_key($returnParams, array_flip($allowedReturnKeys));
    $returnParams = array_filter($returnParams, 'is_scalar');
    redirect('/admin/accountability.php' . ($returnParams ? '?' . http_build_query($returnParams) : ''));
}

$search = substr(trim((string)($_GET['q'] ?? '')), 0, 120);
$role = (string)($_GET['role'] ?? 'all');
$standing = (string)($_GET['standing'] ?? 'all');
$openFilter = (string)($_GET['open'] ?? 'all');
$page = max(1, (int)($_GET['page'] ?? 1));
$selectedUserId = max(0, (int)($_GET['user'] ?? 0));
if (!in_array($role, ['all', 'worker', 'customer'], true)) $role = 'all';
if (!in_array($standing, ['all', 'active', 'restricted', 'suspended'], true)) $standing = 'all';
if (!in_array($openFilter, ['all', 'yes', 'no'], true)) $openFilter = 'all';

$schemaReady = AdminAccountabilityReadModel::schemaReady($pdo);
$userResult = ['users' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
$selectedUser = null;
$incidents = [];
$auditHistory = [];
if ($schemaReady) {
    $userResult = $readModel->listUsers(
        ['search' => $search, 'role' => $role, 'standing' => $standing, 'open' => $openFilter],
        $page
    );
    if ($selectedUserId > 0) {
        $selectedUser = $readModel->getUser($selectedUserId);
        if ($selectedUser) {
            $incidents = $readModel->incidentsForUser($selectedUserId);
            $auditHistory = $readModel->auditHistoryForUser($selectedUserId);
        } else {
            $error = $error ?: 'That worker or customer account could not be found.';
        }
    }
}
$users = $userResult['users'];
$page = (int)$userResult['page'];
$pages = (int)$userResult['pages'];
$totalUsers = (int)$userResult['total'];
$visibleOpenCases = 0;
$visibleConfirmedFindings = 0;
foreach ($users as $row) {
    $visibleOpenCases += (int)$row['open_total'];
    $visibleConfirmedFindings += (int)$row['cancellations_confirmed']
        + (int)$row['complaints_confirmed']
        + (int)$row['disputes_confirmed']
        + (int)$row['no_shows_confirmed'];
}

$queryState = ['q' => $search, 'role' => $role, 'standing' => $standing, 'open' => $openFilter, 'page' => $page];
$returnQuery = http_build_query($queryState + ($selectedUserId > 0 ? ['user' => $selectedUserId] : []));
$makeUrl = static function (array $params): string {
    return BASE_URL . '/admin/accountability.php' . ($params ? '?' . http_build_query($params) : '');
};
$humanize = static function (string $value): string {
    return ucwords(str_replace('_', ' ', $value));
};
$badgeClass = static function (string $status): string {
    if (in_array($status, ['open', 'under_review', 'reported', 'disputed', 'pending', 'pending_admin', 'pending_counterparty'], true)) {
        return 'badge-warning';
    }
    if (in_array($status, ['upheld', 'confirmed_qualifying', 'removed', 'resolved', 'cancelled', 'ended_early'], true)) {
        return 'badge-success';
    }
    if (in_array($status, ['dismissed', 'not_upheld', 'justified_excluded', 'rejected', 'withdrawn', 'recorded'], true)) {
        return 'badge-neutral';
    }
    return 'badge-info';
};
$standingFor = static function (array $account): array {
    if ((int)$account['is_active'] !== 1) {
        return ['Suspended', 'badge-danger'];
    }
    if (!empty($account['booking_restricted_until']) && strtotime((string)$account['booking_restricted_until']) > time()) {
        return ['Booking Restricted until ' . date('M j, Y g:i A', strtotime((string)$account['booking_restricted_until'])), 'badge-warning'];
    }
    return ['Active', 'badge-success'];
};
$evidenceUrl = static function (?string $path): ?string {
    $path = str_replace('\\', '/', trim((string)$path));
    if ($path === '' || !preg_match('#\A(?:uploads|assets/uploads)/[A-Za-z0-9._/-]+\z#', $path) || preg_match('#(?:^|/)\.\.(?:/|$)#', $path)) {
        return null;
    }
    $segments = array_map('rawurlencode', explode('/', $path));
    return BASE_URL . '/' . implode('/', $segments);
};
$pageTitle = 'Worker & Customer Accountability';
include __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/admin_section_nav.php';
?>

<div class="page-header">
  <div>
    <h1>Worker &amp; Customer Accountability</h1>
    <p>Review reports and verified findings without treating an open allegation as misconduct.</p>
  </div>
  <div class="page-header-actions">
    <a class="btn btn-ghost btn-sm" href="<?= BASE_URL ?>/admin/complaints.php?tab=cancellations">Cancellation cases</a>
  </div>
</div>
<?php adminSectionNav('accountability'); ?>
<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success" role="status"><?= e($success) ?></div><?php endif; ?>

<?php if (!$schemaReady): ?>
  <div class="admin-panel admin-empty">Accountability management is unavailable because one or more required case tables or resolution fields are missing.</div>
<?php else: ?>
  <div class="admin-metric-strip accountability-metrics" aria-label="Visible accountability summary">
    <div class="admin-metric"><span>Matching accounts</span><strong><?= number_format($totalUsers) ?></strong></div>
    <div class="admin-metric"><span>Open cases on this page</span><strong><?= number_format($visibleOpenCases) ?></strong></div>
    <div class="admin-metric"><span>Confirmed findings on this page</span><strong><?= number_format($visibleConfirmedFindings) ?></strong></div>
    <div class="admin-metric accountability-metric-note"><span>Counting rule</span><strong>Open allegations are not confirmed</strong></div>
  </div>

  <nav class="accountability-role-tabs" aria-label="Filter by account role">
    <?php foreach (['all' => 'All Users', 'worker' => 'Workers', 'customer' => 'Customers'] as $tabRole => $tabLabel): ?>
      <a class="<?= $role === $tabRole ? 'is-active' : '' ?>" href="<?= e($makeUrl(['role' => $tabRole, 'q' => $search, 'standing' => $standing, 'open' => $openFilter])) ?>" <?= $role === $tabRole ? 'aria-current="page"' : '' ?>><?= e($tabLabel) ?></a>
    <?php endforeach; ?>
  </nav>

  <section class="admin-panel accountability-filter-panel" aria-label="Search and filter accounts">
    <form method="get" class="admin-filterbar">
      <input type="hidden" name="role" value="<?= e($role) ?>">
      <label>Search accounts
        <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="Name, email, or user ID">
      </label>
      <label>Account standing
        <select class="form-control form-select" name="standing">
          <?php foreach (['all' => 'All standings', 'active' => 'Active', 'restricted' => 'Booking Restricted', 'suspended' => 'Suspended'] as $key => $label): ?>
            <option value="<?= e($key) ?>" <?= $standing === $key ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Open cases
        <select class="form-control form-select" name="open">
          <?php foreach (['all' => 'All accounts', 'yes' => 'Has Open Cases', 'no' => 'No Open Cases'] as $key => $label): ?>
            <option value="<?= e($key) ?>" <?= $openFilter === $key ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <button class="btn btn-primary" type="submit">Apply filters</button>
      <a class="btn btn-ghost" href="<?= e($makeUrl(['role' => $role])) ?>">Clear</a>
    </form>
    <p class="accountability-sort-note">Sorted by the highest per-category incident total. Confirmed findings and open/total counts remain separate.</p>
  </section>

  <section class="admin-panel" aria-label="Worker and customer accountability list">
    <div class="admin-workspace-head">
      <div><h2><?= number_format($totalUsers) ?> accounts</h2><p>Metrics show confirmed / total incidents with open counts separate. Matching cancellation or no-show records for the same booking and subject count once.</p></div>
    </div>
    <div class="admin-table-scroll accountability-user-table">
      <table class="table">
        <thead>
          <tr><th>User</th><th>Cancellations</th><th>Complaints</th><th>Disputes</th><th>No-Shows</th><th>Open Cases</th><th>Review</th></tr>
        </thead>
        <tbody>
        <?php if (!$users): ?>
          <tr><td colspan="7" class="admin-empty">No worker or customer accounts match these filters.</td></tr>
        <?php endif; ?>
        <?php foreach ($users as $account): ?>
          <?php [$standingLabel, $standingBadge] = $standingFor($account); ?>
          <?php $accountUrl = $makeUrl($queryState + ['user' => (int)$account['id']]); ?>
          <tr>
            <td>
              <strong><?= e($account['name']) ?></strong>
              <div class="admin-case-detail"><?= e($account['email']) ?> · ID <?= (int)$account['id'] ?></div>
              <div class="accountability-user-badges">
                <span class="badge <?= $account['role'] === 'worker' ? 'badge-info' : 'badge-neutral' ?>"><?= e(ucfirst($account['role'])) ?></span>
                <span class="badge <?= e($standingBadge) ?>"><?= e($standingLabel) ?></span>
              </div>
            </td>
            <?php foreach (['cancellations', 'complaints', 'disputes', 'no_shows'] as $metric): ?>
              <?php $confirmed = (int)$account[$metric . '_confirmed']; $total = (int)$account[$metric . '_total']; $openCount = (int)$account[$metric . '_open']; ?>
              <td>
                <span class="accountability-count"><?= number_format($confirmed) ?> confirmed / <?= number_format($total) ?> total</span>
                <?php if ($openCount > 0): ?><span class="accountability-open-count"><?= number_format($openCount) ?> open</span><?php endif; ?>
              </td>
            <?php endforeach; ?>
            <td>
              <?php if ((int)$account['open_total'] > 0): ?>
                <span class="badge badge-warning"><?= number_format((int)$account['open_total']) ?> Open</span>
              <?php else: ?>
                <span class="badge badge-neutral">None</span>
              <?php endif; ?>
            </td>
            <td><a class="btn btn-primary btn-sm" href="<?= e($accountUrl) ?>">Review &amp; Manage</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="admin-pager">
      <span>Page <?= $page ?> of <?= $pages ?></span>
      <div class="admin-pager-links">
        <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= e($makeUrl(array_merge($queryState, ['page' => $page - 1]))) ?>">Previous</a><?php endif; ?>
        <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= e($makeUrl(array_merge($queryState, ['page' => $page + 1]))) ?>">Next</a><?php endif; ?>
      </div>
    </div>
  </section>

  <?php if ($selectedUser): ?>
    <?php [$selectedStandingLabel, $selectedStandingBadge] = $standingFor($selectedUser); ?>
    <?php
      $categoryCounts = ['cancellation' => 0, 'complaint' => 0, 'dispute' => 0, 'no_show' => 0];
      foreach ($incidents as $incident) {
          if (isset($categoryCounts[$incident['category']])) $categoryCounts[$incident['category']]++;
      }
    ?>
    <dialog class="accountability-modal" id="accountabilityModal" aria-labelledby="accountabilityModalTitle">
      <header class="accountability-modal-header">
        <div>
          <h2 id="accountabilityModalTitle"><?= e($selectedUser['name']) ?></h2>
          <p>ID <?= (int)$selectedUser['id'] ?> · <?= e(ucfirst($selectedUser['role'])) ?> · <span class="badge <?= e($selectedStandingBadge) ?>"><?= e($selectedStandingLabel) ?></span></p>
        </div>
        <button type="button" class="btn btn-ghost accountability-modal-close" data-accountability-close aria-label="Close account review">Close</button>
      </header>
      <nav class="accountability-modal-tabs" aria-label="Account review sections">
        <button type="button" class="is-active" data-accountability-tab="timeline" aria-selected="true">Incident Timeline</button>
        <button type="button" data-accountability-tab="actions" aria-selected="false">Manage Account</button>
        <button type="button" data-accountability-tab="audit" aria-selected="false">Audit History</button>
      </nav>
      <div class="accountability-modal-body">
        <section data-accountability-panel="timeline">
          <div class="accountability-timeline-summary">
            <p>Source records: <strong><?= count($incidents) ?></strong> · Counts deduplicate matching booking/subject cancellation and no-show records. Open allegations are not confirmed unless explicitly upheld.</p>
            <div class="accountability-category-filters" aria-label="Filter incidents by category">
              <?php foreach (['all' => 'All', 'cancellation' => 'Cancellations', 'complaint' => 'Complaints', 'dispute' => 'Disputes', 'no_show' => 'No-Shows'] as $key => $label): ?>
                <button type="button" class="<?= $key === 'all' ? 'is-active' : '' ?>" data-incident-filter="<?= e($key) ?>"><?= e($label) ?><?= $key !== 'all' ? ' (' . (int)$categoryCounts[$key] . ')' : '' ?></button>
              <?php endforeach; ?>
            </div>
          </div>
          <?php if (!$incidents): ?>
            <div class="admin-empty accountability-empty">No incident, complaint, dispute, or cancellation records are linked to this account.</div>
          <?php else: ?>
            <div class="accountability-timeline">
              <?php foreach ($incidents as $incident): ?>
                <?php
                  $category = (string)$incident['category'];
                  $status = (string)$incident['status'];
                  $openCase = (int)$incident['is_open_case'] === 1;
                  $isConfirmed = (int)$incident['is_confirmed_finding'] === 1;
                  $fileUrl = $evidenceUrl($incident['evidence_path'] ?? null);
                  $sourceLabel = match ((string)$incident['source_table']) {
                      'complaints' => 'Complaint',
                      'review_reports' => 'Review report',
                      'booking_accountability_incidents' => 'Accountability incident',
                      'booking_cancellation_cases' => 'Governed cancellation',
                      'booking_status_history' => 'Legacy cancellation history',
                      'booking_settlements' => 'Cash settlement dispute',
                      'booking_travel_authorizations' => 'Completion dispute',
                      default => 'Case',
                  };
                  $canResolve = (
                      $incident['source_table'] === 'complaints' && in_array($status, ['open', 'under_review'], true)
                  ) || (
                      $incident['source_table'] === 'review_reports' && $status === 'pending'
                  ) || (
                      $incident['source_table'] === 'booking_accountability_incidents' && in_array($status, ['reported', 'disputed'], true)
                  ) || (
                      $incident['source_table'] === 'booking_settlements' && $status === 'disputed'
                  ) || (
                      $incident['source_table'] === 'booking_travel_authorizations' && $openCase
                  );
                ?>
                <article class="accountability-incident" data-incident-category="<?= e($category) ?>">
                  <div class="accountability-incident-top">
                    <div>
                      <h3><?= e($humanize($category)) ?> · <?= e($sourceLabel) ?> #<?= (int)$incident['source_id'] ?></h3>
                      <p>
                        <a href="<?= BASE_URL ?>/admin/bookings.php?q=<?= (int)$incident['booking_id'] ?>">Booking #<?= (int)$incident['booking_id'] ?></a>
                        · <?= e(date('D, M j, Y g:i A', strtotime((string)$incident['created_at']))) ?>
                        · Counterpart: <?= e((string)($incident['counterpart_name'] ?: 'Not recorded')) ?>
                      </p>
                    </div>
                    <span class="badge <?= e($badgeClass($status)) ?>"><?= e($humanize($status)) ?></span>
                  </div>
                  <div class="accountability-finding-line">
                    <span class="badge <?= $isConfirmed ? 'badge-danger' : 'badge-neutral' ?>"><?= $isConfirmed ? 'Confirmed finding' : 'Not a confirmed finding' ?></span>
                    <?php if ($openCase): ?><span class="badge badge-warning">Open case</span><?php endif; ?>
                    <span class="accountability-source-label"><?= e(str_replace('_', ' ', (string)$incident['source_table'])) ?></span>
                  </div>
                  <p class="accountability-incident-description"><?= nl2br(e((string)$incident['description'])) ?></p>
                  <?php if (!empty($incident['evidence_text'])): ?>
                    <div class="accountability-evidence-text"><strong>Evidence / response:</strong> <?= nl2br(e((string)$incident['evidence_text'])) ?></div>
                  <?php endif; ?>
                  <?php if ($fileUrl): ?>
                    <?php $isImage = preg_match('/\.(?:jpe?g|png|webp|gif)\z/i', (string)$incident['evidence_path']) === 1; ?>
                    <div class="accountability-evidence">
                      <?php if ($isImage): ?><a href="<?= e($fileUrl) ?>" target="_blank" rel="noopener noreferrer"><img src="<?= e($fileUrl) ?>" alt="Evidence for case #<?= (int)$incident['source_id'] ?>" loading="lazy"></a><?php endif; ?>
                      <a href="<?= e($fileUrl) ?>" target="_blank" rel="noopener noreferrer"><?= $isImage ? 'Open evidence in new tab' : 'View attached evidence' ?></a>
                    </div>
                  <?php endif; ?>
                  <?php if (!empty($incident['resolved_at']) || !empty($incident['resolution_notes'])): ?>
                    <div class="accountability-resolution">
                      <strong>Resolution</strong>
                      <span>
                        <?= !empty($incident['resolved_by']) ? 'Admin #' . (int)$incident['resolved_by'] . ' · ' : '' ?>
                        <?= !empty($incident['resolved_at']) ? e(date('M j, Y g:i A', strtotime((string)$incident['resolved_at']))) : '' ?>
                      </span>
                      <?php if (!empty($incident['resolution_notes'])): ?><p><?= nl2br(e((string)$incident['resolution_notes'])) ?></p><?php endif; ?>
                    </div>
                  <?php endif; ?>

                  <?php if ($canResolve): ?>
                    <form method="post" class="admin-case-form accountability-resolution-form">
                      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                      <input type="hidden" name="action" value="resolve_case">
                      <input type="hidden" name="source_table" value="<?= e((string)$incident['source_table']) ?>">
                      <input type="hidden" name="source_id" value="<?= (int)$incident['source_id'] ?>">
                      <?php if ($incident['source_table'] === 'booking_settlements'): ?>
                        <label>Approved settlement amount (PHP)
                          <input class="form-control" type="number" step="0.01" min="0" name="approved_amount" value="<?= number_format((float)($incident['settlement_amount'] ?? 0), 2, '.', '') ?>" required>
                        </label>
                      <?php endif; ?>
                      <label>Outcome
                        <select class="form-control form-select" name="decision" required>
                          <?php foreach (['upheld' => 'Upheld', 'not_upheld' => 'Not upheld / waive', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed'] as $decisionValue => $decisionLabel): ?>
                            <option value="<?= e($decisionValue) ?>" <?= $incident['source_table'] === 'booking_travel_authorizations' && $decisionValue !== 'resolved' ? 'disabled' : '' ?>><?= e($decisionLabel) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </label>
                      <?php if ($incident['source_table'] === 'review_reports'): ?><p class="accountability-action-note">Upheld removes the review and recalculates the worker rating; other open reports for that review are marked removed.</p><?php endif; ?>
                      <?php if ($incident['source_table'] === 'booking_accountability_incidents' && in_array($category, ['cancellation', 'no_show'], true)): ?><p class="accountability-action-note">“Not upheld / waive” excludes this allegation from confirmed strike counts.</p><?php endif; ?>
                      <label>Resolution notes
                        <textarea class="form-control" name="resolution_notes" rows="3" minlength="5" maxlength="1000" required placeholder="Document the evidence reviewed and the reason for this outcome."></textarea>
                      </label>
                      <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                      <button class="btn btn-primary btn-sm" type="submit">Record case outcome</button>
                    </form>
                  <?php elseif ($incident['source_table'] === 'booking_cancellation_cases' && $status === 'pending_admin'): ?>
                    <form method="post" class="admin-case-form accountability-resolution-form">
                      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                      <input type="hidden" name="action" value="resolve_cancellation_case">
                      <input type="hidden" name="case_id" value="<?= (int)$incident['source_id'] ?>">
                      <label>Booking outcome
                        <select class="form-control form-select" name="decision" required>
                          <?php if (($incident['source_variant'] ?? '') === 'early_termination'): ?>
                            <option value="ended_early">Record work ended early</option>
                          <?php else: ?>
                            <option value="cancelled">Approve cancellation</option>
                            <option value="rejected">Reject cancellation</option>
                          <?php endif; ?>
                        </select>
                      </label>
                      <label>Administrator notes
                        <textarea class="form-control" name="resolution_notes" rows="3" minlength="5" maxlength="1000" required></textarea>
                      </label>
                      <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                      <button class="btn btn-primary btn-sm" type="submit">Finalize cancellation case</button>
                    </form>
                  <?php elseif ($incident['source_table'] === 'booking_cancellation_cases' && $openCase): ?>
                    <p class="accountability-action-note">This case is waiting for the counterparty response. It can be finalized after it moves to administrator review.</p>
                  <?php endif; ?>
                </article>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </section>

        <section data-accountability-panel="actions" hidden>
          <div class="accountability-enforcement-intro">
            <h3>Account enforcement</h3>
            <p>Every action below requires a reason and is written to the administrator audit log.</p>
          </div>
          <div class="accountability-enforcement-grid">
            <form method="post" class="admin-case-form accountability-control">
              <h4>Issue formal warning</h4>
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="action" value="issue_warning">
              <input type="hidden" name="target_user_id" value="<?= (int)$selectedUser['id'] ?>">
              <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
              <label>Warning message
                <textarea class="form-control" name="enforcement_reason" rows="3" minlength="5" maxlength="500" required></textarea>
              </label>
              <button type="submit" class="btn btn-outline btn-sm">Issue warning</button>
            </form>

            <form method="post" class="admin-case-form accountability-control">
              <h4><?= (int)$selectedUser['is_active'] === 1 ? 'Suspend account' : 'Reinstate account' ?></h4>
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="action" value="<?= (int)$selectedUser['is_active'] === 1 ? 'suspend_account' : 'restore_account' ?>">
              <input type="hidden" name="target_user_id" value="<?= (int)$selectedUser['id'] ?>">
              <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
              <label>Reason
                <textarea class="form-control" name="enforcement_reason" rows="3" minlength="5" maxlength="500" required></textarea>
              </label>
              <button type="submit" class="btn <?= (int)$selectedUser['is_active'] === 1 ? 'btn-danger' : 'btn-primary' ?> btn-sm"><?= (int)$selectedUser['is_active'] === 1 ? 'Suspend account' : 'Reinstate account' ?></button>
            </form>

            <?php if ($selectedUser['role'] === 'customer'): ?>
              <?php if (!empty($selectedUser['booking_restricted_until']) && strtotime((string)$selectedUser['booking_restricted_until']) > time()): ?>
                <form method="post" class="admin-case-form accountability-control">
                  <h4>Clear booking restriction</h4>
                  <p>Current expiry: <?= e(date('M j, Y g:i A', strtotime((string)$selectedUser['booking_restricted_until']))) ?></p>
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="action" value="lift_restriction">
                  <input type="hidden" name="target_user_id" value="<?= (int)$selectedUser['id'] ?>">
                  <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                  <label>Reason
                    <textarea class="form-control" name="enforcement_reason" rows="3" minlength="5" maxlength="500" required></textarea>
                  </label>
                  <button type="submit" class="btn btn-ghost btn-sm">Clear restriction</button>
                </form>
              <?php else: ?>
                <form method="post" class="admin-case-form accountability-control" data-restriction-form>
                  <h4>Restrict new bookings</h4>
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="action" value="restrict_customer">
                  <input type="hidden" name="target_user_id" value="<?= (int)$selectedUser['id'] ?>">
                  <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                  <label>Duration
                    <select class="form-control form-select" name="restriction_days" data-restriction-duration required>
                      <option value="3">3 days</option><option value="7">7 days</option><option value="14">14 days</option><option value="30">30 days</option><option value="custom">Custom date and time</option>
                    </select>
                  </label>
                  <label data-custom-expiry hidden>Restriction expires
                    <input class="form-control" type="datetime-local" name="restriction_until" data-restriction-until>
                  </label>
                  <label>Reason
                    <textarea class="form-control" name="enforcement_reason" rows="3" minlength="5" maxlength="500" required></textarea>
                  </label>
                  <button type="submit" class="btn btn-danger btn-sm">Apply booking restriction</button>
                </form>
              <?php endif; ?>
            <?php elseif ($selectedUser['role'] === 'worker'): ?>
              <form method="post" class="admin-case-form accountability-control">
                <h4>Set worker offline</h4>
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="action" value="force_worker_offline">
                <input type="hidden" name="target_user_id" value="<?= (int)$selectedUser['id'] ?>">
                <input type="hidden" name="return_query" value="<?= e($returnQuery) ?>">
                <label>Reason
                  <textarea class="form-control" name="enforcement_reason" rows="3" minlength="5" maxlength="500" required></textarea>
                </label>
                <button type="submit" class="btn btn-ghost btn-sm">Set offline</button>
              </form>
            <?php endif; ?>
          </div>
        </section>

        <section data-accountability-panel="audit" hidden>
          <h3>Audit history</h3>
          <p class="accountability-sort-note">Includes direct account enforcement and logged decisions on linked cases.</p>
          <?php if (!$auditHistory): ?>
            <div class="admin-empty accountability-empty">No enforcement or case-resolution audit entries are linked to this account.</div>
          <?php else: ?>
            <div class="admin-table-scroll accountability-audit-table">
              <table class="table">
                <thead><tr><th>Date</th><th>Administrator</th><th>Action</th><th>Reason</th><th>State change</th></tr></thead>
                <tbody>
                <?php foreach ($auditHistory as $audit): ?>
                  <?php
                    $beforeState = json_decode((string)($audit['before_state'] ?? ''), true);
                    $afterState = json_decode((string)($audit['after_state'] ?? ''), true);
                  ?>
                  <tr>
                    <td><?= e(date('M j, Y g:i A', strtotime((string)$audit['created_at']))) ?></td>
                    <td><?= e((string)$audit['admin_name']) ?></td>
                    <td><strong><?= e($humanize((string)$audit['action'])) ?></strong><div class="admin-case-detail"><?= e((string)$audit['target_type']) ?> #<?= (int)$audit['target_id'] ?></div></td>
                    <td><?= nl2br(e((string)($audit['reason'] ?? ''))) ?></td>
                    <td>
                      <details>
                        <summary>View before / after</summary>
                        <pre class="accountability-audit-json"><?= e(json_encode(['before' => $beforeState, 'after' => $afterState], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}') ?></pre>
                      </details>
                    </td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </section>
      </div>
    </dialog>
  <?php endif; ?>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
  var dialog = document.getElementById('accountabilityModal');
  if (!dialog) return;
  if (typeof dialog.showModal === 'function') dialog.showModal();
  else dialog.setAttribute('open', '');
  var tabButtons = dialog.querySelectorAll('[data-accountability-tab]');
  var panels = dialog.querySelectorAll('[data-accountability-panel]');
  tabButtons.forEach(function (button) {
    button.addEventListener('click', function () {
      var selected = button.getAttribute('data-accountability-tab');
      tabButtons.forEach(function (tab) {
        var active = tab === button;
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      panels.forEach(function (panel) {
        panel.hidden = panel.getAttribute('data-accountability-panel') !== selected;
      });
    });
  });
  var filterButtons = dialog.querySelectorAll('[data-incident-filter]');
  var incidentCards = dialog.querySelectorAll('[data-incident-category]');
  filterButtons.forEach(function (button) {
    button.addEventListener('click', function () {
      var selected = button.getAttribute('data-incident-filter');
      filterButtons.forEach(function (filter) {
        filter.classList.toggle('is-active', filter === button);
      });
      incidentCards.forEach(function (card) {
        card.hidden = selected !== 'all' && card.getAttribute('data-incident-category') !== selected;
      });
    });
  });
  dialog.querySelectorAll('[data-restriction-form]').forEach(function (form) {
    var duration = form.querySelector('[data-restriction-duration]');
    var expiry = form.querySelector('[data-custom-expiry]');
    var input = form.querySelector('[data-restriction-until]');
    function syncExpiry() {
      var custom = duration.value === 'custom';
      expiry.hidden = !custom;
      input.required = custom;
      if (!custom) input.value = '';
    }
    duration.addEventListener('change', syncExpiry);
    syncExpiry();
  });
  dialog.querySelector('[data-accountability-close]').addEventListener('click', function () {
    if (typeof dialog.close === 'function') dialog.close();
    else dialog.removeAttribute('open');
    var url = new URL(window.location.href);
    url.searchParams.delete('user');
    window.history.replaceState({}, '', url.toString());
  });
  dialog.addEventListener('click', function (event) {
    if (event.target === dialog) {
      if (typeof dialog.close === 'function') dialog.close();
      else dialog.removeAttribute('open');
    }
  });
});
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
