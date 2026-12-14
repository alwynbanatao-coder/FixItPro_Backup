<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_WORKER);
$user = getCurrentUser();
$pdo  = getDB();
$wp   = getCurrentWorkerProfile();
if (!$wp) { http_response_code(503); exit('Your worker profile is unavailable. Please contact support.'); }
$categories = $pdo->query('SELECT id,name FROM categories WHERE is_active=1 ORDER BY name')->fetchAll();
$error = '';
$success = '';

require_once __DIR__ . '/../includes/worker_profile_workflows.php';
$identitySchemaReady = workerIdentitySchemaReady($pdo);
$groupedIdentity = false;
$pendingIdentity = false;
$canReplaceIdentity = false;
$identityAdvice = '';
$correctionRounds = 0;
if ($identitySchemaReady) {
    $q=$pdo->prepare('SELECT status,submission_group FROM worker_verifications WHERE worker_id=? AND submission_group IS NOT NULL ORDER BY id DESC LIMIT 1');
    $q->execute([$wp['id']]);$identityRow=$q->fetch(PDO::FETCH_ASSOC);
    $groupedIdentity=(bool)$identityRow;$pendingIdentity=($identityRow['status'] ?? null)==='pending';
    if ($pendingIdentity) {
        $precheckReady=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='worker_identity_prechecks'")->fetchColumn()===1;
        if ($precheckReady) {
            $q=$pdo->prepare('SELECT status,ocr_results FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?');
            $q->execute([$wp['id'],$identityRow['submission_group']]);$precheck=$q->fetch(PDO::FETCH_ASSOC);
            $correctionRounds=workerIdentityCorrectionRounds($pdo,(int)$wp['id']);
            if ($precheck) {
                $checks=json_decode((string)($precheck['ocr_results'] ?? ''),true)['automated_checks'] ?? null;
                $canReplaceIdentity=!(int)$user['is_verified'] && workerIdentityCanReplace($precheck,$correctionRounds);
                if (is_array($checks)) {
                    $reasons = is_array($checks['reasons'] ?? null) ? $checks['reasons'] : [];
                    $identityAdvice=match($checks['recommendation'] ?? '') {
                        'resubmission_recommended' => in_array('severe_blur', $reasons, true)
                            ? 'Your ID photo is too blurry. Please upload a clearer image.'
                            : (in_array('unsupported_school_id', $reasons, true) || in_array('document_type_mismatch', $reasons, true) || in_array('possible_document_type_mismatch', $reasons, true)
                                ? 'Document type does not match your selection. Please upload the correct ID.'
                                : (in_array('labeled_name_differs', $reasons, true)
                                    ? 'We could not confirm that the name on your ID matches your registration details. Review your information, retake the ID, or leave it for administrator review.'
                                    : 'Your ID photo could not be read clearly. Please retake the entire ID in good lighting with readable text.')),
                        'processing_failed' => 'Automatic reading could not finish. You may submit clearer photos or leave this submission for administrator review.',
                        'needs_manual_review' => 'Your complete ID and selfie have been submitted and are awaiting administrator review.',
                        default => 'Preliminary screening is complete. An administrator will make the final decision.'
                    };
                }
            }
        }
        if ($identityAdvice==='') $identityAdvice='Your ID and selfie are being screened. An administrator will make the final decision.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    try {
        $action = profileText($_POST, 'upload_type', 20, true);
        if (!in_array($action, ['verification','certification','identity_group'], true)) throw new DomainException('Invalid upload request.');
        $manualReviewEligible = $action === 'identity_group'
            && is_array($_SESSION['identity_precheck_results']['front'] ?? null)
            && ($_SESSION['identity_precheck_results']['front']['status'] ?? '') === 'escalated'
            && !empty($_SESSION['identity_precheck_results']['front']['manual_review_available']);
        if ($action==='identity_group') submitWorkerIdentityEvidence($pdo,(int)$user['id'],$_POST,$_FILES);
        else {
            $file = $_FILES[$action === 'verification' ? 'document' : 'certificate'] ?? [];
            $reused = false;
            submitWorkerDocument($pdo, (int)$user['id'], $action, $_POST, $file, $reused);
        }
        $flashLabel = $action === 'certification' ? 'Trade credential' : 'Identity verification';
        flash('success', $manualReviewEligible
            ? 'Your checked ID and selfie were submitted. Your identity verification is awaiting administrator review.'
            : ($action === 'certification' && $reused
                ? 'This certificate was already submitted. The existing credential was reused.'
                : $flashLabel . ' submitted. Check its review status below.'));
        redirect('/worker/verification.php' . (($_GET['return'] ?? '') === 'services' ? '?return=services#trade-credentials' : ''));
    } catch (Throwable $e) {
        $error = $e instanceof DomainException || $e instanceof InvalidArgumentException
            || ($e instanceof RuntimeException && !$e instanceof PDOException)
            ? $e->getMessage() : 'Could not save your submission. Please try again.';
        if ($e instanceof PDOException) error_log('Worker document transaction failed.');
    }
}

$verificationStmt = $pdo->prepare('SELECT * FROM worker_verifications WHERE worker_id=? ORDER BY created_at DESC');
$verificationStmt->execute([$wp['id']]);
$verifications = $verificationStmt->fetchAll();
$certificationStmt = $pdo->prepare('SELECT wc.*, c.name AS category_name FROM worker_certifications wc LEFT JOIN categories c ON c.id=wc.category_id WHERE wc.worker_id=? ORDER BY wc.created_at DESC');
$certificationStmt->execute([$wp['id']]);
$certifications = $certificationStmt->fetchAll();

function submissionBadge(string $status): string {
    $class = ['pending'=>'badge-warning','approved'=>'badge-success','rejected'=>'badge-danger'][$status] ?? 'badge-neutral';
    return '<span class="badge ' . $class . '">' . e(ucfirst($status)) . '</span>';
}

$pageTitle = 'Verification & Certifications';
$extraHead = '<link rel="stylesheet" href="' . e(BASE_URL) . '/assets/css/worker_phase3b.css?v=' . filemtime(__DIR__ . '/../assets/css/worker_phase3b.css') . '">';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header worker-page-header worker-verification-header"><div><h1>Verification &amp; Credentials</h1><p>Review identity status and attach evidence for your service applications.</p></div><a class="btn btn-outline" href="<?= BASE_URL ?>/worker/profile.php#identity-verification">My account</a></div>
<?php if (($_GET['return'] ?? '') === 'services'): ?><p><a class="btn btn-outline" href="<?= e(BASE_URL) ?>/worker/profile.php?specific_services=1">← Return to service application</a> Your selected services and prices are saved in this browser.</p><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger" role="alert" aria-live="polite"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="worker-verification-intro">
  <div>
    <strong>Identity and service credentials are reviewed separately.</strong>
    <p>Approved documents can support individual service applications.</p>
  </div>
  <?php if (BookingPricing::specificQuoteEnabled($pdo)): ?>
  <a href="<?= BASE_URL ?>/worker/profile.php?specific_services=1" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:4px;">
    <?= svgIcon('wrench', 14) ?> Services &amp; pricing
  </a>
  <?php endif; ?>
</div>

<div class="verification-grid">
  <div class="card">
    <h2 class="worker-section-title">Government ID</h2>
    <?php if ($groupedIdentity && $pendingIdentity && !$canReplaceIdentity): ?>
      <p class="alert alert-info" role="status"><?= e($identityAdvice) ?></p>
      <p>Your ID and selfie remain private. Professional certifications have a separate review process.</p>
    <?php elseif ((int)$user['is_verified']===1): ?>
      <p class="alert alert-success" role="status">Your government ID is approved. Service credentials remain a separate review.</p>
    <?php elseif ($identitySchemaReady && !(int)$user['is_verified']): ?>
    <div class="identity-notice">
      <div class="identity-notice-icon"><?= svgIcon('shield', 22) ?></div>
      <div class="identity-notice-body">
        <div class="identity-notice-title">Government ID & Selfie Verification</div>
        <p class="identity-notice-text"><?= $canReplaceIdentity ? e($identityAdvice) . ' The current submission remains available for administrator review until you submit a replacement.' : ($groupedIdentity ? 'Your previous submission was not approved. Please provide a clear, complete replacement set.' : 'Provide clear photos of your valid government ID and a selfie.') ?> Documents are privately reviewed before worker profile activation.</p>
        <div class="identity-notice-specs">
          <span class="identity-spec-pill">JPG or PNG</span>
          <span class="identity-spec-pill">Max 5 MB each</span>
          <span class="identity-spec-pill">Flat & well-lit</span>
        </div>
      </div>
    </div>
    <form id="identityResubmitForm" method="POST" enctype="multipart/form-data" data-loading>
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="upload_type" value="identity_group">
      <div class="form-group">
        <label for="identity_type">Government ID type <span class="identity-slot-req" aria-hidden="true">*</span></label>
        <select id="identity_type" name="identity_type" class="form-control" required>
          <option value="">Select your ID</option>
          <?php foreach (['Philippine National ID','Philippine Passport',"Driver's License",'PRC Professional ID','UMID'] as $identityOption): ?>
          <option value="<?= e($identityOption) ?>"><?= e($identityOption) ?></option>
          <?php endforeach; ?>
        </select>
        <p class="form-text" style="margin-top:0.35rem">Provide clear photos of the ID front / photo page and your selfie.</p>
      </div>

      <div class="identity-mode-group">
        <span class="identity-mode-legend">Capture method</span>
        <div class="identity-mode-toggle" role="radiogroup" aria-label="Capture method">
          <label class="identity-mode-pill active">
            <input type="radio" name="capture_mode" value="camera" checked>
            <span class="identity-mode-icon"><?= svgIcon('camera', 18) ?></span>
            <span class="identity-mode-label">Use Camera</span>
            <span class="identity-mode-badge">Recommended</span>
          </label>
          <label class="identity-mode-pill">
            <input type="radio" name="capture_mode" value="manual">
            <span class="identity-mode-icon"><?= svgIcon('upload', 18) ?></span>
            <span class="identity-mode-label">Upload Files</span>
          </label>
        </div>
      </div>
      <div id="identityCamera" class="identity-camera-container" hidden>
        <div class="identity-camera-viewfinder">
          <video id="identityVideo" autoplay playsinline muted aria-label="Camera preview"></video>
          <div class="identity-camera-guide" aria-hidden="true"></div>
        </div>
        <div class="identity-camera-controls">
          <button type="button" class="btn btn-primary btn-sm" id="capturePhoto"><?= svgIcon('camera', 16) ?> Capture Photo</button>
          <button type="button" class="btn btn-ghost btn-sm" id="stopCamera"><?= svgIcon('x-mark', 14) ?> Close Camera</button>
        </div>
      </div>
      <div id="identityCaptureStatus" class="identity-status-banner" role="status" aria-live="polite">
        <span class="identity-status-icon" aria-hidden="true"><?= svgIcon('alert', 16) ?></span>
        <span class="identity-status-text"></span>
      </div>
      <?php
      $slotSteps = ['front' => 1, 'selfie' => 2];
      $slotTitles = [
          'front' => 'ID Front / Passport Photo Page',
          'selfie'=> 'Selfie'
      ];
      $slotHints = [
          'front' => 'Capture the full front side of your ID card or passport photo page.',
          'selfie'=> 'Look straight at the camera. Ensure your face is centered and clearly lit.'
      ];
      foreach (['front','selfie'] as $kind):
      ?>
      <div class="identity-slot identity-slot-card" id="identitySlot_<?= $kind ?>">
        <div class="identity-slot-header">
          <div class="identity-slot-title-wrap">
            <span class="identity-slot-step" id="identityStep_<?= $kind ?>"><?= $slotSteps[$kind] ?></span>
            <label for="identity_<?= $kind ?>" class="identity-slot-title"><?= e($slotTitles[$kind]) ?> <span class="identity-slot-req" aria-hidden="true">*</span></label>
          </div>
          <span class="identity-slot-badge" id="identityBadge_<?= $kind ?>">Required</span>
        </div>
        <p class="identity-slot-hint"><?= e($slotHints[$kind]) ?></p>
        <?php if ($kind === 'front'): ?>
        <p class="identity-attempt-policy">Manual review becomes available after 3 different photos pass the quality check but fail automated matching. Duplicate photos and severe photo-quality issues do not count.</p>
        <?php endif; ?>

        <div class="identity-action-row">
          <button type="button" class="btn btn-primary btn-sm identity-camera-button" data-kind="<?= $kind ?>">
            <?= svgIcon('camera', 16) ?> <span>Take Photo</span>
          </button>
          <div class="identity-manual identity-manual-wrap" hidden>
            <input id="identity_<?= $kind ?>" type="file" name="identity_<?= $kind ?>" accept="image/jpeg,image/png">
          </div>
        </div>

        <div class="identity-preview-wrap" id="identityPreviewWrap_<?= $kind ?>" hidden>
          <img id="identityPreview_<?= $kind ?>" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg'/%3E" alt="<?= e($slotTitles[$kind]) ?> preview" class="identity-preview-thumb">
          <div class="identity-preview-meta">
            <span class="identity-preview-status"><?= svgIcon('checkmark', 14) ?> Photo captured</span>
            <button type="button" class="btn btn-ghost btn-sm identity-retake" data-kind="<?= $kind ?>">
              <?= svgIcon('x-mark', 14) ?> <span class="identity-retake-label">Retake Photo</span>
            </button>
          </div>
        </div>

        <?php if ($kind === 'front'): ?>
        <div class="identity-precheck-box" id="identityPrecheckWrap_<?= $kind ?>" hidden>
          <div class="identity-precheck-header">
            <span class="identity-precheck-title">Automated Pre-Check</span>
            <span class="identity-precheck-overall" id="precheckOverall_<?= $kind ?>">Pending</span>
          </div>
          <div class="identity-precheck-grid">
            <div class="precheck-item" id="precheckItem_quality_<?= $kind ?>">
              <div class="precheck-item-icon"><?= svgIcon('shield', 14) ?></div>
              <div class="precheck-item-info">
                <span class="precheck-item-label">Photo Quality</span>
                <span class="precheck-item-val" id="precheckVal_quality_<?= $kind ?>">Pending</span>
              </div>
            </div>
            <div class="precheck-item" id="precheckItem_type_<?= $kind ?>">
              <div class="precheck-item-icon"><?= svgIcon('document', 14) ?></div>
              <div class="precheck-item-info">
                <span class="precheck-item-label">Government ID Type</span>
                <span class="precheck-item-val" id="precheckVal_type_<?= $kind ?>">Pending</span>
              </div>
            </div>
            <div class="precheck-item" id="precheckItem_name_<?= $kind ?>">
              <div class="precheck-item-icon"><?= svgIcon('user', 14) ?></div>
              <div class="precheck-item-info">
                <span class="precheck-item-label">Registered Name</span>
                <span class="precheck-item-val" id="precheckVal_name_<?= $kind ?>">Pending</span>
              </div>
            </div>
          </div>
          <div class="precheck-message" id="precheckMsg_<?= $kind ?>" role="status"></div>
          <div class="precheck-state-notice" id="precheckStateNotice_<?= $kind ?>" role="status" aria-live="polite" hidden></div>
          <p class="precheck-attempt-count" id="precheckAttemptCount_<?= $kind ?>" role="status" aria-live="polite">Only new photos that pass the quality check use one of your 3 attempts.</p>
          <div class="precheck-manual-review-prompt" id="precheckManualReview_<?= $kind ?>" hidden>
            <strong>Manual review is available.</strong> Three distinct, clear ID photos failed automated matching. This is not in the admin queue yet. Submit the checked ID and selfie to request administrator review.
          </div>
          <div class="precheck-name-mismatch-prompt" id="precheckNameMismatch_<?= $kind ?>" hidden style="margin-top:0.5rem;padding:0.6rem 0.75rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-sm);font-size:0.75rem;">
            <?= svgIcon('info', 14) ?> <span>Is your account name different from your ID? You can update your registered name in <a href="/worker/profile.php" style="color:var(--color-primary);text-decoration:underline;font-weight:600;">My Profile</a> before submitting.</span>
          </div>
        </div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
      <button class="btn btn-primary" type="submit" id="submitIdentityBtn" style="margin-top:1.25rem;width:100%"><?= svgIcon('shield', 18) ?> <span id="submitIdentityLabel" data-default-label="<?= e($canReplaceIdentity ? 'Submit corrected ID and selfie' : 'Submit complete identity set') ?>"><?= e($canReplaceIdentity ? 'Submit corrected ID and selfie' : 'Submit complete identity set') ?></span></button>
    </form>
    <?php else: ?>
    <form method="POST" enctype="multipart/form-data" data-loading>
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="upload_type" value="verification">
      <div class="form-group"><label for="document_type">Document Type *</label><select id="document_type" name="document_type" class="form-control" required><option value="">Select document</option><option>National ID</option><option>Driver's License</option><option>TIN ID</option><option>Passport</option><option>Other Government ID</option></select></div>
      <div class="form-group"><label for="document">File *</label><input id="document" aria-describedby="worker-document-hint" type="file" name="document" class="form-control" accept="image/jpeg,image/png,application/pdf" required><small class="form-text" id="worker-document-hint">JPG, PNG, or PDF, maximum 5MB.</small></div>
      <button class="btn btn-primary" type="submit">Submit for Review</button>
    </form>
    <?php endif; ?>
  </div>
  <div class="card" id="trade-credentials" style="align-self:start;">
    <h2 class="worker-section-title">Trade &amp; Service Credentials</h2>
    <p style="color:var(--text-secondary);font-size:.9rem;line-height:1.5;margin:.35rem 0 .85rem;">Trade credentials (TESDA NC II/III, PRC License, DENR EMB Clearance, and work certificates) are now uploaded directly per category inside <strong>Services &amp; Pricing</strong> so you can attach them right while applying for services.</p>
    <a class="btn btn-primary" href="<?= e(BASE_URL) ?>/worker/profile.php?specific_services=1#category-credentials">Go to Services &amp; Pricing →</a>
  </div>
</div>

<div class="verification-grid" style="margin-top:1.5rem">
  <div class="card"><h2 class="worker-section-title">Verification Submissions</h2><?php if (!$verifications): ?><p>No verification documents submitted yet.</p><?php else: ?><div style="display:flex;flex-direction:column;gap:.75rem"><?php foreach ($verifications as $item): ?><div class="worker-submission-row"><a href="<?= BASE_URL ?>/api/serve_document.php?type=verification&id=<?= (int)$item['id'] ?>" target="_blank"><?= e($item['document_type']) ?><?= !empty($item['evidence_kind']) ? ' · '.e(ucfirst($item['evidence_kind'])) : '' ?></a><?= submissionBadge($item['status']) ?></div><?php endforeach; ?></div><?php endif; ?></div>
  <div class="card"><h2 class="worker-section-title">Certification Submissions</h2><?php if (!$certifications): ?><p>No certifications submitted yet.</p><?php else: ?><div style="display:flex;flex-direction:column;gap:.75rem"><?php foreach ($certifications as $item): ?><div class="worker-submission-row"><div><a href="<?= BASE_URL ?>/api/serve_document.php?type=certification&id=<?= (int)$item['id'] ?>" target="_blank"><?= e($item['cert_name']) ?></a><small style="display:block;color:var(--text-muted)"><?= e($item['issuing_body'] ?: ($item['category_name'] ?? '')) ?></small></div><?= submissionBadge($item['status']) ?></div><?php endforeach; ?></div><?php endif; ?></div>
</div>
<?php if ($identitySchemaReady && (!$pendingIdentity || $canReplaceIdentity) && (int)$user['is_verified']!==1): ?><script src="<?= BASE_URL ?>/assets/js/identity_capture.js?v=<?= filemtime(__DIR__ . '/../assets/js/identity_capture.js') ?>"></script><?php endif; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
