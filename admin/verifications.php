<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/worker_identity_checks.php';
requireLogin(ROLE_ADMIN);
if (isset($_GET['specific_services'])) { $specificServiceMode='review'; require __DIR__.'/../includes/specific_service_management_page.php'; exit; }
$pdo = getDB();
$admin = getCurrentUser();
$identitySchemaReady = workerIdentitySchemaReady($pdo);
$precheckTableReady = $identitySchemaReady && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='worker_identity_prechecks'")->fetchColumn() === 1;
$attemptHistoryReady = $precheckTableReady && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='worker_identity_prechecks'
      AND COLUMN_NAME IN ('attempt_count','escalated_at','escalation_reason','attempt_logs_json')")->fetchColumn() === 4;

$currentType = $_GET['type'] ?? 'verification';
$allowedTypes = ['verification', 'certification', 'portfolio', 'all'];
if (!in_array($currentType, $allowedTypes, true)) {
    $currentType = 'verification';
}

$statusFilter = $_GET['status'] ?? 'pending';
$statusFilter = in_array($statusFilter, ['all', 'pending', 'approved', 'rejected', 'archived'], true) ? $statusFilter : 'pending';
$checkFilter = $_GET['check'] ?? 'all';
$checkFilter = $currentType === 'verification' && in_array($checkFilter, ['all','prechecks_passed','needs_manual_review','resubmission_recommended','processing_failed','not_checked'], true)
    ? $checkFilter : 'all';
$search = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = ITEMS_PER_PAGE;
$error = '';

// All review, account state, audit and notification writes commit together.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    try {
        $type = profileText($_POST, 'item_type', 20, true);
        $id = validatedInteger($_POST['id'] ?? null, 'Submission', 1, PHP_INT_MAX);
        $action = profileText($_POST, 'moderation_action', 20, true);
        if ($action === 'retry_ocr') {
            if ($type !== 'verification') throw new DomainException('OCR retry is only available for identity verifications.');
            $vStmt = $pdo->prepare("SELECT worker_id, submission_group, status FROM worker_verifications WHERE id=?");
            $vStmt->execute([$id]);
            $verifRow = $vStmt->fetch(PDO::FETCH_ASSOC);
            if (!$verifRow || $verifRow['status'] !== 'pending') {
                throw new DomainException('Only pending identity verifications can be retried.');
            }
            $exe = 'C:\\Program Files\\Tesseract-OCR\\tesseract.exe';
            if (!is_file($exe)) throw new DomainException('Tesseract executable is unavailable.');

            $lockAcquired = (int)$pdo->query("SELECT GET_LOCK('fixitpro_identity_ocr_admin_retry', 10)")->fetchColumn() === 1;
            if (!$lockAcquired) throw new DomainException('Another OCR operation is currently running. Please try again in a few moments.');
            try {
                recordWorkerIdentityPrecheck($pdo, (int)$verifRow['worker_id'], $verifRow['submission_group'], 'processing');
                processWorkerIdentityOcr($pdo, (int)$verifRow['worker_id'], $verifRow['submission_group'], $exe);
                runWorkerIdentityAutomatedChecks($pdo, (int)$verifRow['worker_id'], $verifRow['submission_group']);
            } finally {
                $pdo->query("SELECT RELEASE_LOCK('fixitpro_identity_ocr_admin_retry')");
            }
            flash('success', 'OCR processing re-executed successfully.');
            redirect('/admin/verifications.php?' . http_build_query(['type'=>$currentType,'status'=>$statusFilter,'check'=>$checkFilter,'q'=>$search,'page'=>$page]));
        }
        $notes = profileText($_POST, 'admin_notes', 65535);
        $extra = [];
        if (!empty($_POST['verify_supervision'])) $extra['verify_supervision'] = 1;
        if (!empty($_POST['verify_environmental'])) $extra['verify_environmental'] = 1;
        if ($type === 'certification' && $action === 'approve') foreach (['cert_name','issuing_body','regulatory_scope','certificate_number','issued_date','expiry_date','requires_expiry_date'] as $field) $extra[$field] = $_POST[$field] ?? '';
        moderateWorkerSubmission($pdo, (int)$admin['id'], $type, $id, $action, $notes, $extra);
        flash('success', $action === 'resubmit' ? ($type === 'certification' ? 'Trade credential correction requested.' : 'Identity resubmission requested.') : ucfirst($type) . ' ' . ($action === 'approve' ? 'approved' : 'rejected') . '.');
        redirect('/admin/verifications.php?' . http_build_query(['type'=>$currentType,'status'=>$statusFilter,'check'=>$checkFilter,'q'=>$search,'page'=>$page]));
    } catch (Throwable $exception) {
        $error = $exception instanceof DomainException || $exception instanceof InvalidArgumentException
            ? $exception->getMessage() : 'Unable to update this submission. No review changes were saved. Please try again.';
        if (!$exception instanceof DomainException && !$exception instanceof InvalidArgumentException) error_log('Worker submission moderation transaction failed.');
    }
}

// ── Tab Badge Counts ────────────────────────────────────────
$pendingVerifs = (int)$pdo->query("SELECT COUNT(*) FROM worker_verifications x WHERE x.status='pending'" . ($identitySchemaReady ? " AND (x.submission_group IS NULL OR x.id=(SELECT MIN(y.id) FROM worker_verifications y WHERE y.worker_id=x.worker_id AND y.submission_group=x.submission_group))" : ''))->fetchColumn();
$precheckCounts = ['prechecks_passed'=>0,'needs_manual_review'=>0,'resubmission_recommended'=>0,'processing_failed'=>0,'not_checked'=>$pendingVerifs];
if ($precheckTableReady) {
    $summary = workerIdentityPendingReviewCounts($pdo);
    foreach ($precheckCounts as $key=>$_) $precheckCounts[$key]=(int)($summary[$key] ?? 0);
}
$pendingCerts  = (int)$pdo->query("SELECT COUNT(*) FROM worker_certifications WHERE status='pending'")->fetchColumn();
$pendingPort   = (int)$pdo->query("SELECT COUNT(*) FROM portfolio_images WHERE status='pending'")->fetchColumn();

// ── Query Specific Tab Data ─────────────────────────────────
$items = [];
$totalCount = 0;
$totalPages = 1;

if ($currentType === 'portfolio') {
    $portWhere = [];
    $portParams = [];
    if ($statusFilter !== 'all') {
        $portWhere[] = 'p.status = ?';
        $portParams[] = $statusFilter;
    }
    if ($search !== '') {
        $portWhere[] = '(u.name LIKE ? OR u.email LIKE ? OR p.caption LIKE ?)';
        array_push($portParams, "%{$search}%", "%{$search}%", "%{$search}%");
    }
    $whereSql = $portWhere ? 'WHERE ' . implode(' AND ', $portWhere) : '';

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM portfolio_images p JOIN worker_profiles wp ON wp.id = p.worker_id JOIN users u ON u.id = wp.user_id {$whereSql}");
    $countStmt->execute($portParams);
    $totalCount = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalCount / $limit));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $limit;

    $portStmt = $pdo->prepare("
        SELECT p.id, p.status, p.file_path, p.caption AS submission_name, p.created_at, p.reviewed_at, p.admin_notes,
               NULL AS issuing_body, NULL AS category_id, NULL AS category_name, NULL AS category_status,
               NULL AS credential_type, NULL AS regulatory_scope, NULL AS certificate_number,
               NULL AS supervising_license_number, NULL AS supervision_status,
               NULL AS accredited_entity_name, NULL AS environmental_clearance_status,
               NULL AS expiry_date, NULL AS requires_expiry_date,
               u.id AS user_id, wp.id AS worker_profile_id,
               u.name AS worker_name, u.email, 'portfolio' AS item_type
        FROM portfolio_images p
        JOIN worker_profiles wp ON wp.id = p.worker_id
        JOIN users u ON u.id = wp.user_id
        {$whereSql}
        ORDER BY (p.status = 'pending') DESC, p.created_at DESC
        LIMIT {$limit} OFFSET {$offset}
    ");
    $portStmt->execute($portParams);
    $items = $portStmt->fetchAll();
} else {
    $statusSql = $statusFilter === 'all' ? '' : ' AND x.status=?';
    $identityRowSql = $identitySchemaReady ? " AND (x.submission_group IS NULL OR x.id=(SELECT MIN(y.id) FROM worker_verifications y WHERE y.worker_id=x.worker_id AND y.submission_group=x.submission_group))" : '';
    $checkJoinSql = $precheckTableReady ? ' LEFT JOIN worker_identity_prechecks pc ON pc.worker_id=x.worker_id AND pc.submission_group=x.submission_group' : '';
    $checkSql = '';
    if ($checkFilter === 'not_checked' && $precheckTableReady) $checkSql = " AND JSON_EXTRACT(pc.ocr_results,'$.automated_checks.recommendation') IS NULL";
    elseif ($checkFilter !== 'all' && $checkFilter !== 'not_checked') $checkSql = $precheckTableReady
        ? " AND JSON_UNQUOTE(JSON_EXTRACT(pc.ocr_results,'$.automated_checks.recommendation'))=?" : ' AND 1=0';
    $searchSql = $search === '' ? '' : ' AND (u.name LIKE ? OR u.email LIKE ? OR x.document_type LIKE ?)';
    $verificationParams = $statusFilter === 'all' ? [] : [$statusFilter];
    if ($search !== '') {
        array_push($verificationParams, "%{$search}%", "%{$search}%", "%{$search}%");
    }
    if ($checkFilter !== 'all' && $checkFilter !== 'not_checked' && $precheckTableReady) $verificationParams[]=$checkFilter;
    $certificationSearchSql = $search === '' ? '' : ' AND (u.name LIKE ? OR u.email LIKE ? OR x.cert_name LIKE ? OR x.issuing_body LIKE ?)';
    $certificationParams = $statusFilter === 'all' ? [] : [$statusFilter];
    if ($search !== '') {
        array_push($certificationParams, "%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%");
    }

    $eligibilitySchemaReady = function_exists('workerEligibilitySchemaReady') && workerEligibilitySchemaReady($pdo);
    $queries = [];
    $allParams = [];
    if ($currentType === 'all' || $currentType === 'verification') {
        if ($eligibilitySchemaReady) {
            $queries[] = "
                SELECT x.id, x.status, x.file_path, x.created_at, x.reviewed_at, x.admin_notes,
                       x.document_type AS submission_name, NULL AS issuing_body,
                       NULL AS category_id, NULL AS category_name, NULL AS category_status,
                       NULL AS credential_type, NULL AS regulatory_scope, NULL AS certificate_number,
                       NULL AS supervising_license_number, NULL AS supervision_status,
                       NULL AS accredited_entity_name, NULL AS environmental_clearance_status,
                       NULL AS expiry_date, NULL AS requires_expiry_date,
                       u.id AS user_id, wp.id AS worker_profile_id,
                       u.name AS worker_name, u.email, 'verification' AS item_type
                FROM worker_verifications x
                JOIN worker_profiles wp ON wp.id=x.worker_id
                JOIN users u ON u.id=wp.user_id
                {$checkJoinSql}
                WHERE 1=1{$statusSql}{$searchSql}{$identityRowSql}{$checkSql}
            ";
        } else {
            $queries[] = "
                SELECT x.id, x.status, x.file_path, x.created_at, x.reviewed_at, x.admin_notes,
                       x.document_type AS submission_name, NULL AS issuing_body,
                       NULL AS category_id, NULL AS category_name, NULL AS category_status,
                       NULL AS credential_type, NULL AS regulatory_scope, NULL AS certificate_number,
                       NULL AS supervising_license_number, NULL AS supervision_status,
                       NULL AS accredited_entity_name, NULL AS environmental_clearance_status,
                       NULL AS expiry_date, NULL AS requires_expiry_date,
                       u.id AS user_id, wp.id AS worker_profile_id,
                       u.name AS worker_name, u.email, 'verification' AS item_type
                FROM worker_verifications x
                JOIN worker_profiles wp ON wp.id=x.worker_id
                JOIN users u ON u.id=wp.user_id
                {$checkJoinSql}
                WHERE 1=1{$statusSql}{$searchSql}{$identityRowSql}{$checkSql}
            ";
        }
        $allParams = array_merge($allParams, $verificationParams);
    }
    if ($currentType === 'all' || $currentType === 'certification') {
        if ($eligibilitySchemaReady) {
            $queries[] = "
                SELECT x.id, x.status, x.file_path, x.created_at, x.reviewed_at, x.admin_notes,
                       x.cert_name AS submission_name, x.issuing_body,
                       x.category_id, c.name AS category_name, ws.status AS category_status,
                       x.credential_type, x.regulatory_scope, x.certificate_number,
                       x.supervising_license_number, x.supervision_status,
                       x.accredited_entity_name, x.environmental_clearance_status,
                       x.expiry_date, x.requires_expiry_date,
                       u.id AS user_id, wp.id AS worker_profile_id,
                       u.name AS worker_name, u.email, 'certification' AS item_type
                FROM worker_certifications x
                JOIN worker_profiles wp ON wp.id=x.worker_id
                JOIN users u ON u.id=wp.user_id
                LEFT JOIN categories c ON c.id=x.category_id
                LEFT JOIN worker_services ws ON ws.worker_id=x.worker_id AND ws.category_id=x.category_id
                WHERE 1=1{$statusSql}{$certificationSearchSql}
            ";
        } else {
            $queries[] = "
                SELECT x.id, x.status, x.file_path, x.created_at, x.reviewed_at, x.admin_notes,
                       x.cert_name AS submission_name, x.issuing_body,
                       NULL AS category_id, NULL AS category_name, NULL AS category_status,
                       NULL AS credential_type, NULL AS regulatory_scope, NULL AS certificate_number,
                       NULL AS supervising_license_number, NULL AS supervision_status,
                       NULL AS accredited_entity_name, NULL AS environmental_clearance_status,
                       NULL AS expiry_date, NULL AS requires_expiry_date,
                       u.id AS user_id, wp.id AS worker_profile_id,
                       u.name AS worker_name, u.email, 'certification' AS item_type
                FROM worker_certifications x
                JOIN worker_profiles wp ON wp.id=x.worker_id
                JOIN users u ON u.id=wp.user_id
                WHERE 1=1{$statusSql}{$certificationSearchSql}
            ";
        }
        $allParams = array_merge($allParams, $certificationParams);
    }

    if ($currentType === 'all') {
        $portfolioSearch = $search === '' ? '' : ' AND (u.name LIKE ? OR u.email LIKE ? OR x.caption LIKE ?)';
        $portfolioParams = $statusFilter === 'all' ? [] : [$statusFilter];
        if ($search !== '') {
            array_push($portfolioParams, "%{$search}%", "%{$search}%", "%{$search}%");
        }
        if ($eligibilitySchemaReady) {
            $queries[] = "SELECT x.id,x.status,x.file_path,x.created_at,x.reviewed_at,x.admin_notes,
                COALESCE(x.caption,'Work sample') AS submission_name,NULL AS issuing_body,
                NULL AS category_id, NULL AS category_name, NULL AS category_status,
                NULL AS credential_type, NULL AS regulatory_scope, NULL AS certificate_number,
                NULL AS supervising_license_number, NULL AS supervision_status,
                NULL AS accredited_entity_name, NULL AS environmental_clearance_status,
                NULL AS expiry_date, NULL AS requires_expiry_date,
                u.id AS user_id, wp.id AS worker_profile_id,
                u.name AS worker_name,u.email,'portfolio' AS item_type
                FROM portfolio_images x JOIN worker_profiles wp ON wp.id=x.worker_id JOIN users u ON u.id=wp.user_id
                WHERE 1=1{$statusSql}{$portfolioSearch}";
        } else {
            $queries[] = "SELECT x.id,x.status,x.file_path,x.created_at,x.reviewed_at,x.admin_notes,
                COALESCE(x.caption,'Work sample') AS submission_name,NULL AS issuing_body,
                NULL AS category_id, NULL AS category_name, NULL AS category_status,
                NULL AS credential_type, NULL AS regulatory_scope, NULL AS certificate_number,
                NULL AS supervising_license_number, NULL AS supervision_status,
                NULL AS accredited_entity_name, NULL AS environmental_clearance_status,
                NULL AS expiry_date, NULL AS requires_expiry_date,
                u.id AS user_id, wp.id AS worker_profile_id,
                u.name AS worker_name,u.email,'portfolio' AS item_type
                FROM portfolio_images x JOIN worker_profiles wp ON wp.id=x.worker_id JOIN users u ON u.id=wp.user_id
                WHERE 1=1{$statusSql}{$portfolioSearch}";
        }
        $allParams = array_merge($allParams, $portfolioParams);
    }
    $queueSql = implode(' UNION ALL ', $queries);
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM ({$queueSql}) queue_items");
    $countStmt->execute($allParams);
    $totalCount = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalCount / $limit));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $limit;
    $itemsStmt = $pdo->prepare("SELECT * FROM ({$queueSql}) queue_items ORDER BY (status='pending') DESC, created_at DESC LIMIT {$limit} OFFSET {$offset}");
    $itemsStmt->execute($allParams);
    $items = $itemsStmt->fetchAll();
}

// The stored worker_services status can predate current credential rules. Show the
// same live eligibility decision used by workers and booking validation.
if (!empty($items) && ($eligibilitySchemaReady ?? false)) {
    require_once __DIR__ . '/../includes/classes/WorkerCategoryEligibilityService.php';
    $categoryEligibility = new WorkerCategoryEligibilityService($pdo, null, true);
    foreach ($items as &$item) {
        if ($item['item_type'] !== 'certification' || empty($item['category_id'])) continue;
        $decision = $categoryEligibility->evaluateCategoryEligibility(
            (int)$item['worker_profile_id'], (int)$item['category_id']
        );
        $item['category_status'] = $decision['state'];
        $item['category_reason'] = $decision['eligible'] ? '' : $decision['reason'];
    }
    unset($item);
}

$identityEvidenceMap = [];
$identityPrecheckMap = [];
$identityRegistrationMap = [];
$identityAuditMap = [];
$evidenceParentMap = [];
if ($identitySchemaReady) {
    $ids = array_values(array_map('intval', array_column(array_filter($items, static fn($item) => $item['item_type']==='verification'), 'id')));
    if ($ids) {
        foreach ($ids as $identityId) $evidenceParentMap[$identityId]=$identityId;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $q = $pdo->prepare("SELECT parent.id AS parent_id, child.id, child.evidence_kind, child.capture_method,
                u.phone AS worker_phone, u.created_at AS registered_at
            FROM worker_verifications parent JOIN worker_verifications child
              ON child.worker_id=parent.worker_id AND child.submission_group=parent.submission_group
            JOIN worker_profiles wp ON wp.id=parent.worker_id JOIN users u ON u.id=wp.user_id
            WHERE parent.id IN ($placeholders)
            ORDER BY CASE child.evidence_kind WHEN 'front' THEN 1 WHEN 'back' THEN 2 WHEN 'selfie' THEN 3 ELSE 4 END, child.id");
        $q->execute($ids);
        foreach ($q->fetchAll() as $row) {
            $identityEvidenceMap[(int)$row['parent_id']][] = $row;
            $evidenceParentMap[(int)$row['id']] = (int)$row['parent_id'];
            $identityRegistrationMap[(int)$row['parent_id']] = ['phone'=>$row['worker_phone'],'registered_at'=>$row['registered_at']];
        }

        // The precheck migration may not be installed yet. Keep legacy review usable.
        if ($precheckTableReady) {
            $attemptHistoryColumns = $attemptHistoryReady
                ? 'p.attempt_count,p.escalated_at,p.escalation_reason,p.attempt_logs_json'
                : 'NULL AS attempt_count,NULL AS escalated_at,NULL AS escalation_reason,NULL AS attempt_logs_json';
            $precheckQuery = $pdo->prepare("SELECT parent.id AS parent_id, p.status, p.ocr_results, {$attemptHistoryColumns}
                FROM worker_verifications parent JOIN worker_identity_prechecks p
                  ON p.worker_id=parent.worker_id AND p.submission_group=parent.submission_group
                WHERE parent.id IN ($placeholders)");
            $precheckQuery->execute($ids);
            foreach ($precheckQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $identityPrecheckMap[(int)$row['parent_id']] = $row;
            }
        }
        $auditIds=array_values(array_unique(array_keys($evidenceParentMap)));
        $auditPlaceholders=implode(',',array_fill(0,count($auditIds),'?'));
        $auditQuery=$pdo->prepare("SELECT a.target_id,a.action,a.reason,a.created_at,u.name AS reviewer_name
            FROM admin_audit_log a JOIN users u ON u.id=a.admin_id
            WHERE a.target_type='verification' AND a.target_id IN ($auditPlaceholders)
            ORDER BY a.created_at DESC,a.id DESC");
        $auditQuery->execute($auditIds);
        foreach ($auditQuery->fetchAll(PDO::FETCH_ASSOC) as $row)
            $identityAuditMap[$evidenceParentMap[(int)$row['target_id']]][]=$row;
    }
}

function moderationBadge(string $status): string {
    $class = ['pending'=>'badge-warning','approved'=>'badge-success','rejected'=>'badge-danger'][$status] ?? 'badge-neutral';
    $semanticClass = ['pending'=>'admin-status-warning','approved'=>'admin-status-success','rejected'=>'admin-status-danger'][$status] ?? '';
    return '<span class="badge ' . $class . ($semanticClass !== '' ? ' admin-status-badge ' . $semanticClass : '') . '">' . e(ucfirst($status)) . '</span>';
}

$pageTitle = 'Worker Verifications & Moderation';
$shellModule = BASE_URL . '/assets/js/shell_pages/admin_verifications.js?v=' . filemtime(__DIR__ . '/../assets/js/shell_pages/admin_verifications.js');
include __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/admin_section_nav.php';
?>

<div class="page-header">
  <div>
    <h1><?= svgIcon('shield', 28, 'icon-md') ?> Worker Verification &amp; Qualifications</h1>
    <p>Review Government IDs, trade certifications, portfolio samples, and service-level applications separately.</p>
  </div>
  <a class="btn btn-primary" href="?specific_services=1">Service Qualifications Queue</a>
</div>
<?php adminSectionNav($currentType === 'certification' ? 'credentials' : 'identity'); ?>

<?php if ($error): ?><div class="alert alert-danger" role="alert" aria-live="polite"><?= e($error) ?></div><?php endif; ?>
<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>

<!-- ── Navigation Tabs ──────────────────────────────────────── -->
<div class="tabs-nav" role="tablist" aria-label="Verification queues" style="display:flex;gap:.5rem;margin-bottom:1.5rem;border-bottom:1px solid var(--border);padding-bottom:.5rem;flex-wrap:wrap;">
  <a data-async-tab role="tab" aria-selected="<?= $currentType === 'verification' ? 'true' : 'false' ?>" href="?type=verification" class="btn btn-sm <?= $currentType === 'verification' ? 'btn-primary is-active' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('shield', 16) ?> ID Verifications
    <?php if ($pendingVerifs > 0): ?>
      <span class="badge admin-status-badge admin-status-danger" style="font-size:0.75rem;padding:.15rem .45rem;border-radius:9999px;"><?= $pendingVerifs ?></span>
    <?php endif; ?>
  </a>
  <a data-async-tab role="tab" aria-selected="<?= $currentType === 'certification' ? 'true' : 'false' ?>" href="?type=certification" class="btn btn-sm <?= $currentType === 'certification' ? 'btn-primary is-active' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('checkmark', 16) ?> Skill Certifications
    <?php if ($pendingCerts > 0): ?>
      <span class="badge admin-status-badge admin-status-danger" style="font-size:0.75rem;padding:.15rem .45rem;border-radius:9999px;"><?= $pendingCerts ?></span>
    <?php endif; ?>
  </a>
  <a data-async-tab role="tab" aria-selected="<?= $currentType === 'portfolio' ? 'true' : 'false' ?>" href="?type=portfolio" class="btn btn-sm <?= $currentType === 'portfolio' ? 'btn-primary is-active' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('image', 16) ?> Portfolio Images
    <?php if ($pendingPort > 0): ?>
      <span class="badge badge-warning" style="font-size:0.75rem;padding:.15rem .45rem;border-radius:9999px;color:#000;"><?= $pendingPort ?></span>
    <?php endif; ?>
  </a>
</div>

<?php if ($currentType === 'verification'): ?>
<section class="identity-review-summary" aria-label="Pending identity review summary">
  <?php foreach (['all'=>['Pending applications',$pendingVerifs],
                  'prechecks_passed'=>['Prechecks passed',$precheckCounts['prechecks_passed']],
                  'needs_manual_review'=>['Manual review',$precheckCounts['needs_manual_review']],
                  'resubmission_recommended'=>['Worker correction needed',$precheckCounts['resubmission_recommended']],
                  'processing_failed'=>['Processing failed',$precheckCounts['processing_failed']],
                  'not_checked'=>['Not checked',$precheckCounts['not_checked']]] as $outcome=>[$label,$count]): ?>
    <a data-async-tab class="identity-review-count <?= $checkFilter===$outcome?'is-selected':'' ?>"
       href="?<?= e(http_build_query(['type'=>'verification','status'=>'pending','check'=>$outcome,'q'=>$search])) ?>"
       <?= $checkFilter===$outcome?'aria-current="true"':'' ?>>
      <strong><?= (int)$count ?></strong><span><?= e($label) ?></span>
    </a>
  <?php endforeach; ?>
</section>
<?php if (!$precheckTableReady): ?>
  <p class="alert alert-warning" role="status">Automated identity checks are unavailable until the precheck database upgrade is installed. Manual review remains available.</p>
<?php else: ?>
  <p class="identity-review-disclaimer">Automated findings guide review. They do not establish ID authenticity or approve a worker.</p>
<?php endif; ?>
<?php endif; ?>

<!-- Filter controls -->
<div class="card mb-3" style="padding:1rem 1.5rem">
  <form method="GET" style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
    <input type="hidden" name="type" value="<?= e($currentType) ?>">
    <label class="sr-only" for="admin-submission-search">Search worker or submission</label>
    <input id="admin-submission-search" type="search" name="q" class="form-control" placeholder="Search worker, document, or caption" value="<?= e($search) ?>" style="max-width:320px">
    <label class="sr-only" for="admin-submission-status">Filter by submission status</label>
    <select id="admin-submission-status" name="status" class="form-control" style="max-width:180px" onchange="this.form.submit()">
      <option value="pending" <?= $statusFilter==='pending'?'selected':'' ?>>Pending First</option>
      <option value="all" <?= $statusFilter==='all'?'selected':'' ?>>All Statuses</option>
      <option value="approved" <?= $statusFilter==='approved'?'selected':'' ?>>Approved</option>
      <option value="rejected" <?= $statusFilter==='rejected'?'selected':'' ?>>Rejected</option>
      <?php if ($currentType !== 'portfolio'): ?>
      <option value="archived" <?= $statusFilter==='archived'?'selected':'' ?>>Archived</option>
      <?php endif; ?>
    </select>
    <?php if ($currentType === 'verification'): ?>
      <label class="sr-only" for="admin-precheck-filter">Filter by automated precheck recommendation</label>
      <select id="admin-precheck-filter" name="check" class="form-control" style="max-width:220px" onchange="this.form.submit()">
        <?php foreach (['all'=>'All precheck outcomes','prechecks_passed'=>'Prechecks passed','needs_manual_review'=>'Needs manual review','resubmission_recommended'=>'Resubmission suggested','processing_failed'=>'Processing failed','not_checked'=>'Not checked'] as $value=>$label): ?>
          <option value="<?= e($value) ?>" <?= $checkFilter===$value?'selected':'' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>
    <button type="submit" class="btn btn-primary btn-sm">Search</button>
    <a href="<?= BASE_URL ?>/admin/verifications.php?type=<?= e($currentType) ?>" class="btn btn-ghost btn-sm">Clear</a>
    <span style="margin-left:auto;color:var(--text-muted);font-size:.875rem"><?= $totalCount ?> results</span>
  </form>
</div>

<!-- Table view -->
<div class="table-wrapper">
  <table class="<?= $currentType==='verification'?'identity-review-table':'' ?>">
    <thead>
      <tr>
        <th>Worker</th>
        <th>Type</th>
        <th><?= $currentType === 'portfolio' ? 'Preview & Caption' : 'Document / Certification' ?></th>
        <th>File</th>
        <th>Status</th>
        <th>Submitted</th>
        <th>Reviewed</th>
        <th>Notes</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $item): ?>
      <?php if ($item['item_type'] === 'verification' && !empty($identityEvidenceMap[(int)$item['id']])): ?>
        <?php
          $precheck = $identityPrecheckMap[(int)$item['id']] ?? null;
          $ocr = json_decode((string)($precheck['ocr_results'] ?? ''), true);
          $ocrImages = is_array($ocr) && isset($ocr['images']) && is_array($ocr['images']) ? $ocr['images'] : [];
          $automatedChecks = is_array($ocr) && isset($ocr['automated_checks']) && is_array($ocr['automated_checks'])
            ? $ocr['automated_checks'] : null;
          $attemptLogs = json_decode((string)($precheck['attempt_logs_json'] ?? ''), true);
          if (!is_array($attemptLogs)) $attemptLogs = $automatedChecks['attempt_logs'] ?? [];
          if (!is_array($attemptLogs)) $attemptLogs = [];
          $attemptCount = (int)($precheck['attempt_count'] ?? $automatedChecks['attempt_count'] ?? count($attemptLogs));
          $escalationReason = (string)($precheck['escalation_reason'] ?? $automatedChecks['escalation_reason'] ?? '');
          $ocrNameHint = workerIdentityOcrNameHint($ocrImages, $automatedChecks['name'] ?? null);
          $registration = $identityRegistrationMap[(int)$item['id']] ?? [];
          $rowOutcome = $automatedChecks['recommendation'] ?? null;
          $outcomeBadgeClass = match($rowOutcome) {
            'prechecks_passed' => 'badge-outcome-passed',
            'needs_manual_review' => 'badge-outcome-review',
            'resubmission_recommended' => 'badge-outcome-resubmit',
            'processing_failed' => 'badge-outcome-failed',
            default => 'badge-outcome-notchecked',
          };
          $outcomeLabel = match($rowOutcome) {
            'prechecks_passed' => 'Ready for final review',
            'needs_manual_review' => ($automatedChecks['name']['status'] ?? '')==='mismatch' ? 'Possible name mismatch · manual review' : 'Manual review needed',
            'resubmission_recommended' => 'Worker correction needed',
            'processing_failed' => 'OCR inconclusive · manual review',
            default => 'Screening in progress',
          };
        ?>
        <tr id="row-<?= (int)$item['id'] ?>" class="identity-summary-row <?= $item['status']==='pending' ? 'is-pending' : '' ?>">
          <td data-label="Worker">
            <strong><?= e($item['worker_name']) ?></strong>
            <small style="display:block;color:var(--text-muted)"><?= e($item['email']) ?></small>
          </td>
          <td data-label="Type">
            <span class="badge badge-neutral">Verification</span>
          </td>
          <td data-label="Document">
            <div style="font-weight:600;color:var(--text-primary);"><?= e($item['submission_name']) ?></div>
            <div style="font-size:0.75rem;color:var(--text-muted);margin-top:2px;">
              <?= count($identityEvidenceMap[(int)$item['id']]) ?> private files uploaded
            </div>
          </td>
          <td data-label="Evidence">
            <div style="display:flex;flex-direction:column;gap:4px;">
              <?php foreach ($identityEvidenceMap[(int)$item['id']] as $evidence): ?>
                <?php
                  $kindLabel = match($evidence['evidence_kind']) {
                    'front'  => 'ID Front',
                    'back'   => 'ID Back',
                    'selfie' => 'Selfie',
                    default  => ucfirst((string)$evidence['evidence_kind']),
                  };
                  $fileUrl = BASE_URL . '/api/serve_document.php?type=verification&id=' . (int)$evidence['id'];
                ?>
                <button type="button" onclick="viewImage('<?= $fileUrl ?>', '<?= addslashes(e($item['worker_name'] . ' — ' . $kindLabel)) ?>')" class="btn btn-ghost btn-xs" style="padding:1px 6px;line-height:1.3;cursor:pointer;justify-content:flex-start;" title="Quick preview <?= e($kindLabel) ?>">
                  <?= svgIcon('eye', 12) ?> <?= e($kindLabel) ?>
                </button>
              <?php endforeach; ?>
            </div>
          </td>
          <td data-label="Decision">
            <?= moderationBadge($item['status']) ?>
            <span class="badge <?= $outcomeBadgeClass ?> mt-1" style="display:inline-block;font-size:0.75rem;text-transform:capitalize;">
              <?= e($outcomeLabel) ?>
            </span>
          </td>
          <td data-label="Submitted" style="font-size:0.875rem;color:var(--text-muted)"><?= e(date('M d, Y H:i', strtotime($item['created_at']))) ?></td>
          <td data-label="Reviewed" style="font-size:0.875rem;color:var(--text-muted)"><?= $item['reviewed_at'] ? e(date('M d, Y H:i', strtotime($item['reviewed_at']))) : ($item['status']==='archived' ? 'Replaced by worker' : '—') ?></td>
          <td data-label="Notes" style="font-size:0.875rem;max-width:180px;">
            <?php if ($item['status']==='rejected'): ?>
              <?php if (($identityAuditMap[(int)$item['id']][0]['action'] ?? '')==='verification.resubmission_requested'): ?>Resubmission requested: <?php endif; ?>
              <?= e($item['admin_notes'] ?: '—') ?>
            <?php else: ?>—<?php endif; ?>
          </td>
          <td data-label="Actions">
            <button type="button" class="btn btn-sm btn-primary identity-workspace-toggle"
                    id="toggle-btn-<?= (int)$item['id'] ?>"
                    aria-expanded="false"
                    aria-controls="workspace-<?= (int)$item['id'] ?>"
                    onclick="toggleVerificationWorkspace(<?= (int)$item['id'] ?>)">
              <span class="toggle-icon" aria-hidden="true">▾</span> View application details
            </button>
          </td>
        </tr>

        <!-- Full-Width Expandable Verification Workspace Drawer -->
        <tr id="workspace-row-<?= (int)$item['id'] ?>" class="identity-workspace-row" style="display:none;">
          <td colspan="9" class="identity-workspace-cell">
            <div id="workspace-<?= (int)$item['id'] ?>" class="identity-workspace" aria-label="Verification workspace for <?= e($item['worker_name']) ?>">

              <!-- Workspace Header -->
              <div class="identity-workspace-header">
                <div class="identity-workspace-title-group">
                  <div class="identity-workspace-badge-row">
                    <span class="badge badge-primary"><?= e($item['submission_name']) ?></span>
                    <span class="badge <?= $outcomeBadgeClass ?>" style="text-transform:capitalize;"><?= e($outcomeLabel) ?></span>
                    <?= moderationBadge($item['status']) ?>
                  </div>
                  <h2 class="identity-workspace-worker-name"><?= e($item['worker_name']) ?></h2>
                  <span class="identity-workspace-subhead" style="display:block;font-size:0.875rem;color:var(--text-muted);margin-bottom:0.5rem;">
                    View application details · <?= $precheck ? e(str_replace('_',' ',(string)$precheck['status'])) : 'not checked' ?>
                  </span>
                  <div class="identity-workspace-meta-grid">
                    <div class="meta-item">
                      <span class="meta-label">Email</span>
                      <span class="meta-val"><?= e($item['email']) ?></span>
                    </div>
                    <div class="meta-item">
                      <span class="meta-label">Phone</span>
                      <span class="meta-val"><?= e((string)(($registration['phone'] ?? null) ?: 'Not provided')) ?></span>
                    </div>
                    <div class="meta-item">
                      <span class="meta-label">Account Created</span>
                      <span class="meta-val"><?= !empty($registration['registered_at']) ? e(date('M d, Y H:i', strtotime($registration['registered_at']))) : 'Unavailable' ?></span>
                    </div>
                    <div class="meta-item">
                      <span class="meta-label">Submitted At</span>
                      <span class="meta-val"><?= e(date('M d, Y H:i', strtotime($item['created_at']))) ?></span>
                    </div>
                  </div>
                </div>
                <button type="button" class="btn btn-ghost btn-sm identity-workspace-close"
                        onclick="toggleVerificationWorkspace(<?= (int)$item['id'] ?>)"
                        aria-label="Close workspace for <?= e($item['worker_name']) ?>">
                  ✕ Close Workspace
                </button>
              </div>

              <!-- Main Workspace 2-Column Body -->
              <div class="identity-workspace-body">

                <!-- Left Column: Protected Identity Evidence Previews -->
                <div class="identity-workspace-evidence-col">
                  <h3 class="identity-section-heading">
                    <?= svgIcon('shield', 18) ?> Protected Identity Documents
                  </h3>
                  <p class="identity-section-sub">
                    Private identity evidence served through access-checked endpoints. Click any image for a high-resolution modal preview.
                  </p>

                  <div class="identity-evidence-cards-grid">
                    <?php foreach ($identityEvidenceMap[(int)$item['id']] as $evidence): ?>
                      <?php
                        $kind = $evidence['evidence_kind'];
                        $kindLabel = match($kind) {
                          'front'  => 'ID front',
                          'back'   => 'ID back',
                          'selfie' => 'Selfie',
                          default  => ucfirst($kind)
                        };
                        $previewAlt = 'Protected ' . $kindLabel . ' preview';
                        $evidenceUrl = BASE_URL . '/api/serve_document.php?type=verification&id=' . (int)$evidence['id'];
                        $methodLabel = $evidence['capture_method'] === 'manual_upload' ? 'Manual Upload' : 'Browser Camera';
                        $qualityInfo = $automatedChecks['image_quality'][$kind] ?? null;
                      ?>
                      <div class="identity-evidence-card">
                        <div class="evidence-card-header">
                          <span class="evidence-kind-badge"><?= e(ucfirst($kindLabel)) ?></span>
                          <span class="evidence-method-badge"><?= e($methodLabel) ?></span>
                        </div>

                        <button type="button" class="evidence-img-container" onclick="viewImage('<?= e($evidenceUrl) ?>', '<?= addslashes(e($item['worker_name'] . ' — ' . $kindLabel)) ?>')" title="Click to preview full-screen" aria-label="Open full preview of <?= e($kindLabel) ?>">
                          <img src="<?= e($evidenceUrl) ?>" loading="lazy" alt="<?= e($previewAlt) ?>">
                          <span class="evidence-img-overlay">
                            <?= svgIcon('eye', 18) ?> <span>Zoom preview</span>
                          </span>
                        </button>

                        <div class="evidence-card-footer">
                          <div class="evidence-quality-pill">
                            <?php if ($kind === 'selfie'): ?>
                              <span class="quality-tag quality-note">Face not scanned</span>
                            <?php elseif ($qualityInfo): ?>
                              <?php
                                $qStatus = $qualityInfo['status'] ?? 'unknown';
                                $qClass = match($qStatus) {
                                  'pass' => 'quality-pass',
                                  'warning' => 'quality-warning',
                                  'invalid' => 'quality-invalid',
                                  default => 'quality-unavailable'
                                };
                              ?>
                              <span class="quality-tag <?= $qClass ?>">
                                Quality: <?= e(ucfirst($qStatus)) ?>
                              </span>
                            <?php else: ?>
                              <span class="quality-tag quality-neutral">Quality: Not checked</span>
                            <?php endif; ?>
                          </div>
                          <a href="<?= e($evidenceUrl) ?>" target="_blank" rel="noopener" class="btn btn-ghost btn-xs evidence-direct-link" title="Open protected file directly in new tab" aria-label="Open protected <?= e($kindLabel) ?> image">
                            <?= svgIcon('document', 13) ?> New Tab
                          </a>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>

                  <div class="identity-selfie-disclaimer">
                    <?= svgIcon('info', 15) ?>
                    <span>Private identity evidence is stored securely for administrator review. Facial recognition or liveness scoring is not performed by the automated runner.</span>
                  </div>
                </div>

                <!-- Right Column: Advisory Findings & OCR Inspector -->
                <div class="identity-workspace-findings-col">
                  <h3 class="identity-section-heading">
                    <?= svgIcon('document', 18) ?> Preliminary Automated Checks &amp; OCR
                  </h3>
                  <p class="identity-section-sub">
                    OCR text assists review only. It does not verify document authenticity or identity.
                  </p>

                  <?php if ($attemptLogs || $attemptCount > 0): ?>
                    <section class="identity-attempt-history" aria-label="Automated ID attempt history">
                      <div class="identity-attempt-history-header">
                        <h4>Automated ID Attempts</h4>
                        <span class="badge <?= $attemptCount >= 3 ? 'badge-warning' : 'badge-neutral' ?>"><?= $attemptCount ?>/3 attempts</span>
                      </div>
                      <?php if (!empty($precheck['escalated_at']) || !empty($automatedChecks['escalated_to_admin'])): ?>
                        <div class="identity-attempt-escalation" role="status">
                          <strong>Escalated for manual review</strong>
                          <?php if (!empty($precheck['escalated_at'])): ?>
                            <span><?= e(date('M j, Y g:i A', strtotime((string)$precheck['escalated_at']))) ?></span>
                          <?php endif; ?>
                          <?php if ($escalationReason !== ''): ?>
                            <p><?= e($escalationReason) ?></p>
                          <?php endif; ?>
                        </div>
                      <?php endif; ?>
                      <div class="identity-attempt-history-grid">
                        <?php foreach (array_values($attemptLogs) as $attemptIndex => $attempt): ?>
                          <?php
                            if (!is_array($attempt)) continue;
                            $attemptNumber = (int)($attempt['attempt_count'] ?? ($attemptIndex + 1));
                            $attemptStatus = empty($attempt['failed_checks']) ? 'Passed' : ($attemptNumber >= 3 ? 'Escalated' : 'Failed');
                            $attemptImageUrl = BASE_URL . '/api/serve_document.php?type=identity_attempt&id=' . (int)$item['id'] . '&attempt=' . $attemptNumber;
                            $attemptImageLabel = $item['worker_name'] . ' — ID attempt ' . $attemptNumber;
                            $attemptImageUrlJs = json_encode($attemptImageUrl, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG);
                            $attemptImageLabelJs = json_encode($attemptImageLabel, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG);
                            $attemptImageAvailable = is_string($attempt['image_path'] ?? null)
                              && preg_match('~^assets/uploads/verifications/[a-f0-9]{32}\.(jpg|png)$~D', $attempt['image_path']);
                            $attemptFailedLabels = [];
                            foreach (($attempt['failed_checks'] ?? []) as $failedCheck) {
                              $attemptFailedLabels[] = match ($failedCheck) {
                                'government_id_type' => 'Government ID Type',
                                'registered_name' => 'Registered Name',
                                default => 'Other check'
                              };
                            }
                            $attemptOcrText = trim((string)($attempt['ocr_text'] ?? ''));
                          ?>
                          <article class="identity-attempt-history-item">
                            <div class="identity-attempt-history-item-header">
                              <strong>Attempt <?= $attemptNumber ?></strong>
                              <span class="badge <?= $attemptStatus === 'Passed' ? 'badge-success' : ($attemptStatus === 'Escalated' ? 'badge-info' : 'badge-warning') ?>"><?= e($attemptStatus) ?></span>
                            </div>
                            <?php if (!empty($attempt['timestamp'])): ?>
                              <time datetime="<?= e((string)$attempt['timestamp']) ?>"><?= e(date('M j, Y g:i A', strtotime((string)$attempt['timestamp']))) ?></time>
                            <?php endif; ?>
                            <?php if ($attemptImageAvailable): ?>
                              <button type="button" class="identity-attempt-photo" onclick="viewImage(<?= e((string)$attemptImageUrlJs) ?>, <?= e((string)$attemptImageLabelJs) ?>)" aria-label="View ID photo for attempt <?= $attemptNumber ?>">
                                <img src="<?= e($attemptImageUrl) ?>" loading="lazy" alt="ID photo uploaded for attempt <?= $attemptNumber ?>">
                                <span>View attempt photo</span>
                              </button>
                            <?php else: ?>
                              <p class="identity-attempt-photo-missing">Attempt photo is unavailable.</p>
                            <?php endif; ?>
                            <p><strong>Failed:</strong> <?= $attemptFailedLabels ? e(implode(' / ', $attemptFailedLabels)) : 'None' ?></p>
                            <details>
                              <summary>OCR findings</summary>
                              <pre><?= e($attemptOcrText !== '' ? $attemptOcrText : 'No OCR text was extracted.') ?></pre>
                            </details>
                          </article>
                        <?php endforeach; ?>
                      </div>
                    </section>
                  <?php endif; ?>

                  <!-- Advisory Findings Card -->
                  <div class="identity-advisory-card">
                    <div class="advisory-card-row">
                      <span class="advisory-row-label">Registered Name:</span>
                      <strong class="advisory-row-val"><?= e($item['worker_name']) ?></strong>
                    </div>
                    <div class="advisory-card-row">
                      <span class="advisory-row-label">OCR Name Candidate:</span>
                      <span class="advisory-row-val font-semibold">
                        <?= $ocrNameHint !== null ? e($ocrNameHint) . ' <span class="unconfirmed-tag">(unconfirmed)</span>' : '<em>Inconclusive / Needs Manual Review</em>' ?>
                      </span>
                    </div>
                    <div class="advisory-card-row">
                      <span class="advisory-row-label">Name Agreement:</span>
                      <span class="advisory-row-val">
                        <?= e(ucfirst(str_replace('_', ' ', (string)($automatedChecks['name']['status'] ?? 'unable_to_determine')))) ?>
                      </span>
                    </div>
                    <div class="advisory-card-row">
                      <span class="advisory-row-label">Duplicate Scan:</span>
                      <span class="advisory-row-val">
                        <?= !empty($automatedChecks['duplicate']['possible_duplicate']) ? '<strong class="text-warning">Review required (signals detected)</strong>' : 'No duplicate signals' ?>
                      </span>
                    </div>
                    <div class="advisory-card-row">
                      <span class="advisory-row-label">Document Authenticity:</span>
                      <span class="advisory-row-val text-muted">
                        Not verified (Authenticity: not checked)
                      </span>
                    </div>

                    <?php if (!empty($automatedChecks['reasons'])): ?>
                      <div class="advisory-reasons-block">
                        <span class="advisory-reasons-title">Advisory Reasons:</span>
                        <ul class="advisory-reasons-list">
                          <?php foreach ($automatedChecks['reasons'] as $reason): ?>
                            <li>
                              <?= e(workerIdentityReasonLabel((string)$reason)) ?>
                              <small class="text-muted" style="display:inline-block;margin-left:4px;">(<?= e(str_replace('_', ' ', (string)$reason)) ?>)</small>
                            </li>
                          <?php endforeach; ?>
                        </ul>
                      </div>
                    <?php endif; ?>

                    <?php if (!empty($automatedChecks['image_quality'])): ?>
                      <?php foreach ($automatedChecks['image_quality'] as $qKind => $qData): ?>
                        <?php if (in_array($qKind, ['front','back'], true) && !empty($qData['reasons'])): ?>
                          <div style="font-size:0.75rem;color:var(--text-secondary);padding-top:4px;">
                            <strong><?= ucfirst($qKind) ?> image quality:</strong>
                            <?= e(implode(', ', array_map(static fn($r) => workerIdentityReasonLabel((string)$r) . ' (' . str_replace('_', ' ', (string)$r) . ')', $qData['reasons']))) ?>
                          </div>
                        <?php endif; ?>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </div>

                  <!-- OCR Text Box with Accessible Tabs -->
                  <div class="identity-ocr-box">
                    <div class="identity-ocr-header">
                      <div class="identity-ocr-tabs" role="tablist" aria-label="OCR document text tabs">
                        <?php if (isset($ocrImages['front'])): ?>
                          <button type="button" role="tab" class="identity-ocr-tab active"
                                  id="tab-front-<?= (int)$item['id'] ?>"
                                  aria-selected="true"
                                  aria-controls="panel-front-<?= (int)$item['id'] ?>"
                                  onclick="switchOcrTab(<?= (int)$item['id'] ?>, 'front')">
                            ID Front OCR
                          </button>
                        <?php endif; ?>
                        <?php if (isset($ocrImages['back'])): ?>
                          <button type="button" role="tab" class="identity-ocr-tab <?= !isset($ocrImages['front']) ? 'active' : '' ?>"
                                  id="tab-back-<?= (int)$item['id'] ?>"
                                  aria-selected="<?= !isset($ocrImages['front']) ? 'true' : 'false' ?>"
                                  aria-controls="panel-back-<?= (int)$item['id'] ?>"
                                  onclick="switchOcrTab(<?= (int)$item['id'] ?>, 'back')">
                            ID Back OCR
                          </button>
                        <?php endif; ?>
                      </div>
                    </div>

                    <?php if (isset($ocrImages['front'])): ?>
                      <div id="panel-front-<?= (int)$item['id'] ?>" role="tabpanel" aria-labelledby="tab-front-<?= (int)$item['id'] ?>" class="identity-ocr-panel">
                        <div class="identity-ocr-status-bar">
                          <span>Front OCR Status: <strong><?= e(ucfirst(str_replace('_', ' ', (string)($ocrImages['front']['status'] ?? 'unknown')))) ?></strong></span>
                          <?php if (in_array(($ocrImages['front']['status'] ?? ''), ['timeout', 'engine_error', 'engine_unavailable'], true) && $item['status'] === 'pending'): ?>
                            <form method="POST" style="display:inline;margin-left:auto;margin-right:8px;">
                              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                              <input type="hidden" name="item_type" value="verification">
                              <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                              <input type="hidden" name="moderation_action" value="retry_ocr">
                              <button class="btn btn-secondary btn-sm" type="submit" style="font-size:0.75rem;padding:2px 8px;cursor:pointer;">
                                <?= svgIcon('refresh', 12) ?> Retry OCR
                              </button>
                            </form>
                          <?php endif; ?>
                          <span class="ocr-advisory-tag">Advisory Document Text</span>
                        </div>
                        <?php if (($ocrImages['front']['status'] ?? '') === 'ok'): ?>
                          <pre class="identity-ocr-text"><?= e((string)($ocrImages['front']['text'] ?? '')) ?: 'No legible text extracted from ID front.' ?></pre>
                        <?php else: ?>
                          <p class="identity-ocr-empty">ID front text was unreadable or unavailable.</p>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>

                    <?php if (isset($ocrImages['back'])): ?>
                      <div id="panel-back-<?= (int)$item['id'] ?>" role="tabpanel" aria-labelledby="tab-back-<?= (int)$item['id'] ?>" class="identity-ocr-panel" style="<?= isset($ocrImages['front']) ? 'display:none;' : '' ?>">
                        <div class="identity-ocr-status-bar">
                          <span>Back OCR Status: <strong><?= e(ucfirst(str_replace('_', ' ', (string)($ocrImages['back']['status'] ?? 'unknown')))) ?></strong></span>
                          <span class="ocr-advisory-tag">Advisory Document Text</span>
                        </div>
                        <?php if (($ocrImages['back']['status'] ?? '') === 'ok'): ?>
                          <pre class="identity-ocr-text"><?= e((string)($ocrImages['back']['text'] ?? '')) ?: 'No legible text extracted from ID back.' ?></pre>
                        <?php else: ?>
                          <p class="identity-ocr-empty">ID back text was unreadable or unavailable.</p>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>

                    <?php if (empty($ocrImages)): ?>
                      <div class="identity-ocr-empty">
                        <p>Automated checks have not completed. No preliminary outcome is available.</p>
                      </div>
                    <?php endif; ?>
                  </div>

                </div>
              </div>

              <!-- Workspace Footer: Decision Actions & Audit History -->
              <div class="identity-workspace-footer">
                <?php if ($item['status'] === 'pending'): ?>
                  <div class="identity-decision-section">
                    <h4 class="identity-decision-title">Administrator Verification Decision</h4>
                    <div class="identity-decision-grid">

                      <!-- Approve Action -->
                      <div class="decision-card decision-approve">
                        <h5>Approve Verification</h5>
                        <p>Grants applicant Verified worker status and enables customer booking. Automated OCR findings are advisory only.</p>
                        <form method="POST" onsubmit="return window.confirm('Confirm administrator approval of <?= addslashes(e($item['worker_name'])) ?>? Automated checks are advisory only.');">
                          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                          <input type="hidden" name="item_type" value="verification">
                          <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                          <input type="hidden" name="moderation_action" value="approve">

                          <button class="btn btn-secondary btn-md w-full" type="submit">
                            <?= svgIcon('checkmark', 16) ?> Approve Worker
                          </button>
                        </form>
                      </div>

                      <!-- Request Resubmission Action -->
                      <div class="decision-card decision-resubmit">
                        <h5>Request Resubmission</h5>
                        <p>Worker will be asked to re-upload documents. Provide a clear reason to guide them.</p>
                        <form method="POST">
                          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                          <input type="hidden" name="item_type" value="verification">
                          <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                          <input type="hidden" name="moderation_action" value="resubmit">

                          <div class="reason-preset-row">
                            <span class="preset-label">Quick fill:</span>
                            <button type="button" class="preset-btn" onclick="fillReason(<?= (int)$item['id'] ?>, 'resubmit', 'Document image is blurred or unreadable. Please capture in a well-lit area with clear focus.')">Blurry ID</button>
                            <button type="button" class="preset-btn" onclick="fillReason(<?= (int)$item['id'] ?>, 'resubmit', 'School/student ID is not accepted. Please provide a valid Philippine government-issued ID (e.g. PhilID, Passport, Driver\'s License, UMID, Postal ID).')">School ID</button>
                          </div>

                          <textarea name="admin_notes" id="resubmit-notes-<?= (int)$item['id'] ?>" class="form-control" rows="3" required aria-label="Reason for identity resubmission" placeholder="Explain what to resubmit..."></textarea>

                          <button class="btn btn-ghost btn-md w-full mt-2" type="submit" data-confirm-danger="Request a new complete government ID and selfie submission from this worker?" data-confirm-word="RESUBMIT">
                            Request Resubmission
                          </button>
                        </form>
                      </div>

                      <!-- Reject Action -->
                      <div class="decision-card decision-reject">
                        <h5>Reject Submission</h5>
                        <p>Rejects the application permanently. Record a specific reason for administrative audit.</p>
                        <form method="POST">
                          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                          <input type="hidden" name="item_type" value="verification">
                          <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                          <input type="hidden" name="moderation_action" value="reject">

                          <div class="reason-preset-row">
                            <span class="preset-label">Quick fill:</span>
                            <button type="button" class="preset-btn" onclick="fillReason(<?= (int)$item['id'] ?>, 'reject', 'Document name does not match registered applicant account details.')">Name Mismatch</button>
                            <button type="button" class="preset-btn" onclick="fillReason(<?= (int)$item['id'] ?>, 'reject', 'Inadmissible or fraudulent document provided.')">Inadmissible</button>
                          </div>

                          <label for="reject-notes-<?= (int)$item['id'] ?>">Rejection reason</label>
                          <textarea name="admin_notes" id="reject-notes-<?= (int)$item['id'] ?>" class="form-control" rows="3" required placeholder="State reason for permanent rejection..."></textarea>

                          <button class="btn btn-danger btn-md w-full mt-2" type="submit" data-confirm-danger="This will reject <?= e($item['worker_name']) ?>'s verification. This cannot be undone." data-confirm-word="REJECT">
                            Reject Application
                          </button>
                        </form>
                      </div>

                    </div>
                  </div>
                <?php else: ?>
                  <div class="identity-finalized-banner">
                    <strong>Decision finalized:</strong> Status is <?= e(ucfirst($item['status'])) ?>.
                    <?php if ($item['admin_notes']): ?>
                      <span style="display:block;margin-top:4px;">Note: <?= e($item['admin_notes']) ?></span>
                    <?php endif; ?>
                  </div>
                <?php endif; ?>

                <!-- Audit History -->
                <div class="identity-audit-section">
                  <h4>Administrator decision history</h4>
                  <?php if (!empty($identityAuditMap[(int)$item['id']])): ?>
                    <ol class="identity-review-history">
                      <?php foreach ($identityAuditMap[(int)$item['id']] as $decision): ?>
                        <li>
                          <strong><?= e(str_replace(['.','_'],' ',$decision['action'])) ?></strong>
                          by <?= e($decision['reviewer_name']) ?> on <?= e(date('M d, Y H:i', strtotime($decision['created_at']))) ?>
                          <?php if ($decision['reason']): ?>
                            <span>Reason: <?= e($decision['reason']) ?></span>
                          <?php endif; ?>
                        </li>
                      <?php endforeach; ?>
                    </ol>
                  <?php else: ?>
                    <p style="font-size:0.875rem;color:var(--text-muted);margin:0.25rem 0 0 0;">No administrator decision recorded for this submission.</p>
                  <?php endif; ?>
                </div>

              </div>

            </div>
          </td>
        </tr>

      <?php elseif ($item['item_type'] === 'certification'): ?>
        <!-- Dedicated Row & Expandable Workspace for Trade Certification -->
        <tr id="cert-row-<?= (int)$item['id'] ?>" class="<?= $item['status']==='pending' ? 'is-pending' : '' ?>">
          <td data-label="Worker">
            <strong><a href="<?= BASE_URL ?>/admin/users.php?q=<?= urlencode($item['email']) ?>" style="color:var(--text-primary);text-decoration:underline;" title="Search worker account"><?= e($item['worker_name']) ?></a></strong>
            <small style="display:block;color:var(--text-muted)"><?= e($item['email']) ?></small>
          </td>
          <td data-label="Category / Trade">
            <?php if (!empty($item['category_name'])): ?>
              <span class="badge <?= in_array((int)($item['category_id'] ?? 0), [1, 2, 6], true) ? 'badge-warning' : 'badge-neutral' ?>">
                <?= e($item['category_name']) ?>
              </span>
              <?php if (in_array((int)($item['category_id'] ?? 0), [1, 2, 6], true)): ?>
                <small style="display:block;font-size:0.75rem;color:var(--text-muted);margin-top:2px;">Restricted Trade</small>
              <?php endif; ?>
            <?php else: ?>
              <span class="badge badge-neutral">Certification</span>
            <?php endif; ?>
          </td>
          <td data-label="Credential">
            <strong><?= e($item['submission_name']) ?></strong>
            <?php if (!empty($item['certificate_number'])): ?>
              <div style="font-size:0.75rem;margin-top:2px;">Cert #: <code><?= e($item['certificate_number']) ?></code></div>
            <?php endif; ?>
            <?php if (!empty($item['issuing_body'])): ?>
              <small style="display:block;color:var(--text-muted);font-size:0.75rem;">Issuer: <?= e($item['issuing_body']) ?></small>
            <?php endif; ?>
            <?php if (!empty($item['expiry_date'])): ?>
              <div style="font-size:0.75rem;margin-top:2px;">
                Exp: <strong><?= e(date('M d, Y', strtotime($item['expiry_date']))) ?></strong>
                <?php if ($item['expiry_date'] < date('Y-m-d')): ?>
                  <span class="badge admin-status-badge admin-status-danger" style="font-size:0.75rem;padding:1px 4px;margin-left:2px;">Expired</span>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </td>
          <td data-label="Evidence">
            <a href="<?= BASE_URL ?>/api/serve_document.php?type=certification&id=<?= (int)$item['id'] ?>" target="_blank" rel="noopener" class="btn btn-ghost btn-xs" style="display:inline-flex;align-items:center;gap:4px;font-size:0.875rem;padding:4px 8px;">
              <?= svgIcon('document', 14) ?> View file
            </a>
          </td>
          <td data-label="Status">
            <div><?= moderationBadge($item['status']) ?></div>
            <?php if (!empty($item['category_status'])): ?>
              <div style="margin-top:4px;">
                <span class="badge <?= match($item['category_status']) { 'eligible' => 'badge-success', 'pending_review' => 'badge-warning', 'correction_needed' => 'badge-warning', 'not_eligible' => 'badge-danger admin-status-badge admin-status-danger', default => 'badge-neutral' } ?>" style="font-size:0.75rem;text-transform:capitalize;">
                  Service: <?= e(str_replace('_',' ',$item['category_status'])) ?>
                </span>
              </div>
              <?php if (!empty($item['category_reason'])): ?>
                <small style="display:block;margin-top:4px;color:var(--text-muted);font-size:0.75rem;line-height:1.35;max-width:240px;">
                  <?= e($item['category_reason']) ?>
                </small>
              <?php endif; ?>
            <?php endif; ?>
          </td>
          <td data-label="Submitted" style="font-size:0.875rem;color:var(--text-muted)"><?= e(date('M d, Y H:i', strtotime($item['created_at']))) ?></td>
          <td data-label="Reviewed" style="font-size:0.875rem;color:var(--text-muted)"><?= $item['reviewed_at'] ? e(date('M d, Y H:i', strtotime($item['reviewed_at']))) : '—' ?></td>
          <td data-label="Reason" style="font-size:0.875rem;max-width:180px;">
            <?= e($item['admin_notes'] ?: '—') ?>
          </td>
          <td data-label="Actions">
            <button type="button" class="btn btn-sm <?= $item['status'] === 'pending' ? 'btn-primary' : 'btn-ghost' ?> cert-workspace-toggle"
                    id="toggle-cert-btn-<?= (int)$item['id'] ?>"
                    aria-expanded="false"
                    aria-controls="cert-workspace-<?= (int)$item['id'] ?>"
                    data-pending="<?= $item['status'] === 'pending' ? '1' : '0' ?>"
                    onclick="toggleCertWorkspace(<?= (int)$item['id'] ?>)">
              <span class="toggle-icon" aria-hidden="true">▾</span> <?= $item['status'] === 'pending' ? 'Review Credential' : 'View Details' ?>
            </button>
          </td>
        </tr>

        <!-- Full-Width Expandable Credential Workspace Drawer -->
        <tr id="cert-workspace-row-<?= (int)$item['id'] ?>" class="identity-workspace-row" style="display:none;">
          <td colspan="9" class="identity-workspace-cell">
            <div id="cert-workspace-<?= (int)$item['id'] ?>" class="identity-workspace" aria-label="Credential review workspace for <?= e($item['worker_name']) ?>">

              <!-- Workspace Header -->
              <div class="identity-workspace-header">
                <div class="identity-workspace-title-group">
                  <div class="identity-workspace-badge-row">
                    <span class="badge badge-warning"><?= e($item['category_name'] ?: 'Trade Category') ?></span>
                    <?php if (!empty($item['credential_type'])): ?>
                      <span class="badge badge-neutral"><?= e(ucfirst(str_replace('_',' ',$item['credential_type']))) ?></span>
                    <?php endif; ?>
                    <?= moderationBadge($item['status']) ?>
                    <?php if (!empty($item['category_status'])): ?>
                      <span class="badge <?= match($item['category_status']) { 'eligible' => 'badge-success', 'pending_review' => 'badge-warning', 'correction_needed' => 'badge-warning', 'not_eligible' => 'badge-danger admin-status-badge admin-status-danger', default => 'badge-neutral' } ?>" style="font-size:0.75rem;">
                        Category: <?= e(ucfirst(str_replace('_',' ',$item['category_status']))) ?>
                      </span>
                    <?php endif; ?>
                  </div>
                  <h2 class="identity-workspace-worker-name"><?= e($item['worker_name']) ?></h2>
                  <span class="identity-workspace-subhead" style="display:block;font-size:0.875rem;color:var(--text-muted);margin-bottom:0.5rem;">
                    <?= e($item['submission_name']) ?> · Submitted on <?= e(date('M d, Y H:i', strtotime($item['created_at']))) ?>
                  </span>
                  <div class="identity-workspace-meta-grid">
                    <div class="meta-item">
                      <span class="meta-label">Worker Account</span>
                      <span class="meta-val"><a href="<?= BASE_URL ?>/admin/users.php?q=<?= urlencode($item['email']) ?>" class="admin-status-orange" style="text-decoration:underline;"><?= e($item['email']) ?></a></span>
                    </div>
                    <div class="meta-item">
                      <span class="meta-label">Certificate / License #</span>
                      <span class="meta-val"><code><?= e($item['certificate_number'] ?: 'Not recorded') ?></code></span>
                    </div>
                    <div class="meta-item">
                      <span class="meta-label">Issuing Body</span>
                      <span class="meta-val"><?= e($item['issuing_body'] ?: 'Unspecified') ?></span>
                    </div>
                    <div class="meta-item">
                      <span class="meta-label">Validity / Expiration</span>
                      <span class="meta-val">
                        <?php if (!empty($item['expiry_date'])): ?>
                          <?= e(date('M d, Y', strtotime($item['expiry_date']))) ?>
                          <?php if ($item['expiry_date'] < date('Y-m-d')): ?>
                            <span class="badge admin-status-badge admin-status-danger" style="font-size:0.75rem;margin-left:4px;">Expired</span>
                          <?php endif; ?>
                        <?php elseif (!empty($item['requires_expiry_date'])): ?>
                          <span style="color:var(--danger)">Expiry Required / Missing</span>
                        <?php else: ?>
                          No expiration required
                        <?php endif; ?>
                      </span>
                    </div>
                    <?php if (!empty($item['supervision_status']) && $item['supervision_status'] !== 'not_required'): ?>
                      <div class="meta-item">
                        <span class="meta-label">Supervision Arrangement</span>
                        <span class="meta-val">
                          <span class="badge <?= $item['supervision_status']==='verified'?'badge-success':'badge-warning' ?>"><?= e(ucfirst($item['supervision_status'])) ?></span>
                          <?php if (!empty($item['supervising_license_number'])): ?>
                            (Lic: <code><?= e($item['supervising_license_number']) ?></code>)
                          <?php endif; ?>
                        </span>
                      </div>
                    <?php endif; ?>
                    <?php if (!empty($item['environmental_clearance_status']) && $item['environmental_clearance_status'] !== 'not_required'): ?>
                      <div class="meta-item">
                        <span class="meta-label">Refrigerant Clearance</span>
                        <span class="meta-val">
                          <span class="badge <?= $item['environmental_clearance_status']==='verified'?'badge-success':'badge-warning' ?>"><?= e(ucfirst($item['environmental_clearance_status'])) ?></span>
                        </span>
                      </div>
                    <?php endif; ?>
                  </div>
                </div>
                <button type="button" class="btn btn-ghost btn-sm identity-workspace-close"
                        onclick="toggleCertWorkspace(<?= (int)$item['id'] ?>)"
                        aria-label="Close workspace for <?= e($item['worker_name']) ?>">
                  ✕ Close Workspace
                </button>
              </div>

              <!-- Main Workspace 2-Column Body -->
              <div class="identity-workspace-body">

                <!-- Left Column: Document File & Scope Verification -->
                <div class="identity-workspace-evidence-col">
                  <h3 class="identity-section-heading">
                    <?= svgIcon('document', 18) ?> Trade Qualification Evidence
                  </h3>

                  <div style="background:var(--bg-secondary);padding:1rem;border-radius:var(--radius-md);border:1px solid var(--border);margin-bottom:1rem;">
                    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.75rem;">
                      <div>
                        <strong style="display:block;font-size:1rem;"><?= e($item['submission_name']) ?></strong>
                        <span style="font-size:0.875rem;color:var(--text-muted);">Uploaded private trade certificate</span>
                      </div>
                      <a href="<?= BASE_URL ?>/api/serve_document.php?type=certification&id=<?= (int)$item['id'] ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:6px;">
                        <?= svgIcon('external-link', 14) ?> Open Document in New Tab
                      </a>
                    </div>
                  </div>

                  <div style="background:var(--bg-secondary);padding:1rem;border-radius:var(--radius-md);border:1px solid var(--border);">
                    <h4 style="font-size:0.875rem;font-weight:700;margin:0 0 0.5rem 0;">Trade Statutory Scope & Guidelines</h4>
                    <div style="font-size:0.875rem;color:var(--text-secondary);line-height:1.5;">
                      <p style="margin:0 0 0.5rem 0;">
                        <strong>Regulatory Scope:</strong> <?= e($item['regulatory_scope'] ? ucfirst(str_replace('_',' ',$item['regulatory_scope'])) : 'Standard residential maintenance') ?>
                      </p>
                      <?php if (in_array((int)($item['category_id'] ?? 0), [1, 2], true)): ?>
                        <div class="alert alert-info" style="font-size:0.75rem;padding:0.5rem;margin:0;line-height:1.4;">
                          <strong>Plumbing & Electrical Statutory Rule:</strong> Vocational certificates (e.g. TESDA NC II) require a verified supervisory arrangement under an active PRC licensee (Master Plumber / Registered Master Electrician / PEE) or PCAB accredited contractor. Check the supervisor checkbox if verifying supervisor details.
                        </div>
                      <?php elseif ((int)($item['category_id'] ?? 0) === 6): ?>
                        <div class="alert alert-info" style="font-size:0.75rem;padding:0.5rem;margin:0;line-height:1.4;">
                          <strong>HVAC Clean Air Act (RA 8749) Rule:</strong> Technicians servicing refrigerant units must hold valid refrigerant handling clearance. Check the clearance checkbox if verified.
                        </div>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>

                <!-- Right Column: Administrative Decisions & Feedback -->
                <div class="identity-workspace-decision-col">
                  <h3 class="identity-section-heading">
                    <?= svgIcon('shield', 18) ?> Administrator Moderation
                  </h3>

                  <?php if ($item['status'] === 'pending'): ?>
                    <div class="identity-decision-grid">

                      <!-- Approve Action -->
                      <div class="decision-card decision-approve">
                        <h5>Approve Credential</h5>
                        <p>Verifies technical qualifications for <?= e($item['category_name'] ?: 'trade') ?>. If profile and safety requirements are complete, category eligibility updates to Eligible.</p>
                        <form method="POST">
                          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                          <input type="hidden" name="item_type" value="certification">
                          <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                          <input type="hidden" name="moderation_action" value="approve">
                          <p style="font-size:.8rem;">Read the uploaded document and record the verified details before approval.</p>
                          <label>Document name<input class="form-control" name="cert_name" maxlength="150" value="<?= e($item['submission_name']) ?>" required></label>
                          <label>Issuing body<input class="form-control" name="issuing_body" maxlength="150" value="<?= e($item['issuing_body'] ?? '') ?>"></label>
                          <label>Trade or scope<input class="form-control" name="regulatory_scope" maxlength="100" value="<?= e($item['regulatory_scope'] ?? '') ?>"></label>
                          <label>Certificate number<input class="form-control" name="certificate_number" maxlength="100" value="<?= e($item['certificate_number'] ?? '') ?>"></label>
                          <label>Issue date<input class="form-control" type="date" name="issued_date" value="<?= e($item['issued_date'] ?? '') ?>"></label>
                          <label>Expiry date<input class="form-control" type="date" name="expiry_date" value="<?= e($item['expiry_date'] ?? '') ?>"></label>
                          <label style="display:flex;align-items:center;gap:.4rem;"><input type="checkbox" name="requires_expiry_date" value="1" <?= !empty($item['requires_expiry_date'])?'checked':'' ?>> Document requires an expiry date</label>

                          <?php if (in_array((int)($item['category_id'] ?? 0), [1, 2], true)): ?>
                            <label style="display:flex;align-items:flex-start;gap:8px;font-size:0.75rem;cursor:pointer;margin-bottom:0.4rem;">
                              <input type="checkbox" name="verify_supervision" value="1" <?= ($item['supervision_status'] ?? '') === 'verified' ? 'checked' : '' ?> style="accent-color:var(--color-primary);margin-top:2px;">
                              <span>Confirm Supervising License Verified (PRC/PCAB)</span>
                            </label>
                          <?php endif; ?>

                          <?php if ((int)($item['category_id'] ?? 0) === 6): ?>
                            <label style="display:flex;align-items:flex-start;gap:8px;font-size:0.75rem;cursor:pointer;margin-bottom:0.4rem;">
                              <input type="checkbox" name="verify_environmental" value="1" <?= ($item['environmental_clearance_status'] ?? '') === 'verified' ? 'checked' : '' ?> style="accent-color:var(--color-primary);margin-top:2px;">
                              <span>Confirm Refrigerant Recovery Clearance (RA 8749) Verified</span>
                            </label>
                          <?php endif; ?>

                          <input type="text" name="admin_notes" class="form-control" placeholder="Optional remarks (e.g. Verified with PRC registry)..." style="font-size:0.875rem;">

                          <button class="btn btn-secondary btn-md w-full mt-2" type="submit" onclick="return window.confirm('Confirm administrator approval of this trade credential?');">
                            <?= svgIcon('checkmark', 16) ?> Approve Credential
                          </button>
                        </form>
                      </div>

                      <!-- Request Correction Action -->
                      <div class="decision-card decision-resubmit">
                        <h5>Request Correction</h5>
                        <p>Worker will be asked to correct or re-submit documents. Category status updates to Correction Needed.</p>
                        <form method="POST">
                          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                          <input type="hidden" name="item_type" value="certification">
                          <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                          <input type="hidden" name="moderation_action" value="resubmit">

                          <div class="reason-preset-row">
                            <span class="preset-label">Quick fill:</span>
                            <button type="button" class="preset-btn" onclick="fillCertReason(<?= (int)$item['id'] ?>, 'resubmit', 'Uploaded document scan is blurry or illegible. Please provide a clear, full-page photo or PDF scan.')">Blurry Scan</button>
                            <button type="button" class="preset-btn" onclick="fillCertReason(<?= (int)$item['id'] ?>, 'resubmit', 'Please provide supervising Master Plumber or Professional Electrical Engineer license details for this trade.')">Need Supervisor</button>
                            <button type="button" class="preset-btn" onclick="fillCertReason(<?= (int)$item['id'] ?>, 'resubmit', 'Submitted credential is expired. Please submit current renewal validation from PRC or TESDA.')">Expired Renewal</button>
                          </div>

                          <textarea name="admin_notes" id="cert-resubmit-notes-<?= (int)$item['id'] ?>" class="form-control" rows="3" required aria-label="Reason for trade credential correction" placeholder="Explain what the worker needs to correct..."></textarea>

                          <button class="btn btn-ghost btn-md w-full mt-2" type="submit" data-confirm-danger="Request correction from worker for this trade credential?" data-confirm-word="RESUBMIT">
                            Request Correction
                          </button>
                        </form>
                      </div>

                      <!-- Reject Action -->
                      <div class="decision-card decision-reject">
                        <h5>Reject Credential</h5>
                        <p>Permanently rejects this credential. Category status remains or updates to Not Eligible.</p>
                        <form method="POST">
                          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                          <input type="hidden" name="item_type" value="certification">
                          <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                          <input type="hidden" name="moderation_action" value="reject">

                          <div class="reason-preset-row">
                            <span class="preset-label">Quick fill:</span>
                            <button type="button" class="preset-btn" onclick="fillCertReason(<?= (int)$item['id'] ?>, 'reject', 'Document does not qualify under statutory trade licensing requirements for this service.')">Non-Qualifying</button>
                            <button type="button" class="preset-btn" onclick="fillCertReason(<?= (int)$item['id'] ?>, 'reject', 'Credential validity has lapsed and is not recognized for commercial service.')">Expired</button>
                            <button type="button" class="preset-btn" onclick="fillCertReason(<?= (int)$item['id'] ?>, 'reject', 'Document submitted belongs to another person or does not match applicant identity.')">Identity Mismatch</button>
                          </div>

                          <label for="cert-reject-notes-<?= (int)$item['id'] ?>">Rejection reason</label>
                          <textarea name="admin_notes" id="cert-reject-notes-<?= (int)$item['id'] ?>" class="form-control" rows="3" required placeholder="State reason for rejection..."></textarea>

                          <button class="btn btn-danger btn-md w-full mt-2" type="submit" data-confirm-danger="This will reject <?= e($item['worker_name']) ?>'s trade credential. This cannot be undone." data-confirm-word="REJECT">
                            Reject Credential
                          </button>
                        </form>
                      </div>

                    </div>
                  <?php else: ?>
                    <div class="identity-finalized-banner">
                      <strong>Decision finalized:</strong> Status is <?= e(ucfirst($item['status'])) ?>.
                      <?php if (!empty($item['admin_notes'])): ?>
                        <span style="display:block;margin-top:4px;">Note: <?= e($item['admin_notes']) ?></span>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>

                </div>

              </div>

            </div>
          </td>
        </tr>

      <?php else: ?>
        <!-- Standard Row for Portfolio -->
        <tr>
          <td data-label="Worker">
            <strong><?= e($item['worker_name']) ?></strong>
            <small style="display:block;color:var(--text-muted)"><?= e($item['email']) ?></small>
          </td>
          <td data-label="Type">
            <span class="badge badge-info">
              Portfolio
            </span>
          </td>
          <td data-label="Submission">
            <div style="display:flex;align-items:center;gap:.75rem;">
              <a href="javascript:void(0)" onclick="viewImage('<?= BASE_URL ?>/api/serve_document.php?type=portfolio&amp;id=<?= (int)$item['id'] ?>', '<?= addslashes(e($item['submission_name'] ?: 'Work Sample')) ?>')" title="Click to preview full image">
                <img src="<?= BASE_URL ?>/api/serve_document.php?type=portfolio&amp;id=<?= (int)$item['id'] ?>" alt="Portfolio sample" style="width:64px;height:48px;object-fit:cover;border-radius:var(--radius-sm);border:1px solid var(--border);cursor:pointer;">
              </a>
              <span style="font-size:0.875rem;font-weight:600;color:var(--text-primary);"><?= e($item['submission_name'] ?: 'Work Sample') ?></span>
            </div>
          </td>
          <td data-label="Evidence">
            <a href="javascript:void(0)" onclick="viewImage('<?= BASE_URL ?>/api/serve_document.php?type=portfolio&amp;id=<?= (int)$item['id'] ?>', '<?= addslashes(e($item['submission_name'] ?: 'Work Sample')) ?>')" style="display:inline-flex;align-items:center;gap:4px;font-size:0.875rem;cursor:pointer;">
              <?= svgIcon('image', 14) ?> Quick preview
            </a>
          </td>
          <td data-label="Decision">
            <?= moderationBadge($item['status']) ?>
          </td>
          <td data-label="Submitted" style="font-size:0.875rem;color:var(--text-muted)"><?= e(date('M d, Y H:i', strtotime($item['created_at']))) ?></td>
          <td data-label="Reviewed" style="font-size:0.875rem;color:var(--text-muted)"><?= $item['reviewed_at'] ? e(date('M d, Y H:i', strtotime($item['reviewed_at']))) : '—' ?></td>
          <td data-label="Reason" style="font-size:0.875rem;max-width:200px;">
            <?= e($item['admin_notes'] ?: '—') ?>
          </td>
          <td data-label="Actions">
            <?php if ($item['status']==='pending'): ?>
            <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:flex-start">
              <form method="POST" onsubmit="return window.confirm('Confirm administrator approval of this submission?');">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="item_type" value="<?= e($item['item_type']) ?>">
                <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                <input type="hidden" name="moderation_action" value="approve">
                <button class="btn btn-secondary btn-sm" type="submit">Approve</button>
              </form>
              <form method="POST" style="display:flex;gap:.35rem;flex-wrap:wrap;align-items:flex-start">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="item_type" value="<?= e($item['item_type']) ?>">
                <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                <input type="hidden" name="moderation_action" value="reject">
                <label for="portfolio-reject-notes-<?= (int)$item['id'] ?>">Rejection reason</label>
                <textarea id="portfolio-reject-notes-<?= (int)$item['id'] ?>" name="admin_notes" class="form-control" rows="3" required placeholder="Rejection reason" style="min-width:160px;max-width:220px;font-size:.875rem;"></textarea>
                <button class="btn btn-danger btn-sm" type="submit" data-confirm-danger="This will reject <?= e($item['worker_name']) ?>'s <?= e($item['item_type']) ?> submission. This cannot be undone." data-confirm-word="REJECT">Reject</button>
              </form>
            </div>
            <?php else: ?>—<?php endif; ?>
          </td>
        </tr>
      <?php endif; ?>
      <?php endforeach; ?>
      <?php if (!$items): ?>
        <tr><td colspan="9" style="text-align:center;padding:3rem;color:var(--text-muted)">No submissions found in this queue.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php if ($totalPages > 1): ?>
<div style="display:flex;gap:.5rem;justify-content:center;margin-top:1.5rem;flex-wrap:wrap">
  <?php for ($pageNumber=1; $pageNumber<=$totalPages; $pageNumber++): ?>
  <a href="?<?= e(http_build_query(['type'=>$currentType, 'page'=>$pageNumber, 'status'=>$statusFilter, 'check'=>$checkFilter, 'q'=>$search])) ?>" class="btn btn-sm <?= $pageNumber===$page?'btn-primary':'btn-ghost' ?>" aria-current="<?= $pageNumber===$page?'page':'false' ?>"><?= $pageNumber ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>



<?php include __DIR__ . '/../includes/footer.php'; ?>
