<?php
// Included only by the existing authenticated worker/admin routes.
require_once __DIR__.'/classes/WorkerSpecificServiceManagement.php';
$role=$specificServiceMode==='worker'?ROLE_WORKER:ROLE_ADMIN;
requireLogin($role);$pdo=getDB();$actor=getCurrentUser();$manager=new WorkerSpecificServiceManagement($pdo);
$pageTitle='Specific service management';$error='';$success='';$batchReport=null;$batchSuccessfulIds=[];
if($manager->ready() && $_SERVER['REQUEST_METHOD']==='POST'){
    verifyCsrf();
    $action = (string)($_POST['service_action'] ?? '');
    if($specificServiceMode==='worker' && $action==='batch_submit'){
        try {
            $rawIds = $_POST['service_ids'] ?? [];
            if (!is_array($rawIds) || count($rawIds) < 1) {
                throw new DomainException('Select at least one service to prepare.');
            }
            $serviceIds = array_values(array_unique(array_filter(array_map(
                static fn($v) => filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
                $rawIds
            ))));
            if (!$serviceIds) {
                throw new DomainException('Select at least one valid service.');
            }
            $submittedCategoryId = $manager->assertSingleCategory($serviceIds);
            $prices = is_array($_POST['starting_prices'] ?? null) ? $_POST['starting_prices'] : [];
            $units = is_array($_POST['starting_price_units'] ?? null) ? $_POST['starting_price_units'] : [];
            $perServiceSummaries = $_POST['evidence_summaries'] ?? [];
            if (!is_array($perServiceSummaries)) {
                throw new DomainException('Enter an evidence summary separately for each service.');
            }
            $perServiceCredentials = $_POST['credentials'] ?? [];
            if (!is_array($perServiceCredentials)) {
                throw new DomainException('Select supporting documents separately for each service.');
            }

            $svcNamesStmt = $pdo->query('SELECT id, name FROM service_catalog');
            $svcNames = [];
            foreach ($svcNamesStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                $svcNames[(int)$sr['id']] = (string)$sr['name'];
            }

            $succeeded = [];
            $failed = [];
            foreach ($serviceIds as $sid) {
                $sName = $svcNames[$sid] ?? ('Service #' . $sid);
                try {
                    $rawSummary = $perServiceSummaries[$sid] ?? '';
                    if (!is_string($rawSummary)) {
                        throw new DomainException('Enter an evidence summary separately for this service.');
                    }
                    $serviceCredentials = $perServiceCredentials[$sid] ?? [];
                    if (!is_array($serviceCredentials)) {
                        throw new DomainException('Select supporting documents separately for this service.');
                    }
                    $manager->submit((int)$actor['id'], (int)$sid, [
                        'starting_price' => (string)($prices[$sid] ?? ''),
                        'starting_price_unit' => (string)($units[$sid] ?? ''),
                        'evidence_summary' => trim($rawSummary),
                        'credentials' => array_values($serviceCredentials),
                    ]);
                    $succeeded[] = $sName;
                    $batchSuccessfulIds[] = (int)$sid;
                } catch (DomainException $e) {
                    $failed[] = $sName . ': ' . $e->getMessage();
                }
            }

            if ($succeeded && !$failed) {
                flash('success', count($succeeded) . ' service application(s) submitted for review: ' . implode(', ', $succeeded) . '.');
                header('Location: ?specific_services=1&submitted=1&category=' . $submittedCategoryId);
                exit;
            }
            if ($succeeded && $failed) {
                $success = count($succeeded) . ' submitted for review (' . implode(', ', $succeeded) . ').';
                $error = count($failed) . ' service(s) could not be submitted: ' . implode(' | ', $failed);
            } else {
                $error = 'No applications were submitted: ' . implode(' | ', $failed);
            }
        } catch (DomainException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = 'Batch submission could not be completed. Refresh and try again.';
        }
    } else {
        try {
            $sid=filter_var($_POST['service_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$sid)throw new DomainException('Choose a service.');
            if($specificServiceMode==='worker'){
                if($action==='activation')$manager->activate((int)$actor['id'],$sid,($_POST['active']??'')==='1');
                elseif($action==='price_only')$manager->confirmStartingPrice((int)$actor['id'],$sid,$_POST['starting_price']??null);
                elseif($action==='submit')$manager->submit((int)$actor['id'],$sid,$_POST);
                else throw new DomainException('Invalid service action.');
            }elseif($specificServiceMode==='references')$manager->reference((int)$actor['id'],$sid,$_POST);
            else {$wid=filter_var($_POST['worker_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$wid||!is_array($_POST['relevance']??[]))throw new DomainException('Invalid application.');$manager->review((int)$actor['id'],$wid,$sid,(string)($_POST['decision']??''),(string)($_POST['reason']??''),$_POST['relevance']??[]);}
                flash('success',$action==='price_only'?'Starting Price updated. Service approval and activation are unchanged.':'Profile changes saved.');
            header('Location: ?specific_services=1'.($action==='price_only'?'&service='.$sid.'#service-'.$sid:''));exit;
        }catch(DomainException $e){$error=$e->getMessage();}catch(Throwable $e){$error='The change could not be saved. Refresh and try again.';}
    }
}
$flashSuccess=getFlash('success')?:'';
if($flashSuccess!=='' && $success==='')$success=$flashSuccess;
$pageTitle = match ($specificServiceMode) {
    'worker' => 'Services & Pricing',
    'references' => 'Specific-Service Reference Prices',
    default => 'Specific-Service Qualification Review',
};
$cutoverActive = BookingPricing::specificQuoteEnabled($pdo);
$subtitle = match ($specificServiceMode) {
    'worker' => $cutoverActive
        ? 'Manage your services, apply for new ones, and set your starting prices.'
        : 'Prepare individual services for the upcoming service booking rollout. Existing category bookings continue separately.',
    'references' => 'Set and publish the approved minimum and maximum labor price range for each service.',
    default => 'Review worker service-level qualifications and linked credentials separately from government ID verification.',
};
if ($specificServiceMode === 'worker') {
    $extraHead = ($extraHead ?? '') . '<link rel="stylesheet" href="' . e(BASE_URL) . '/assets/css/worker_phase3a.css?v=' . filemtime(__DIR__ . '/../assets/css/worker_phase3a.css') . '">';
}
include __DIR__.'/header.php';
?>
<div class="page-header <?= $specificServiceMode === 'worker' ? 'worker-page-header worker-services-header' : '' ?>">
  <div><h1><?= e($pageTitle) ?></h1><p><?= e($subtitle) ?></p></div>
  <div><a class="btn btn-outline" href="?">Return to <?= $specificServiceMode==='worker'?'My Profile':($specificServiceMode==='references'?'Service Categories':'Verifications') ?></a></div>
</div>
<?php if($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif ?>
<?php if($success): ?><div class="alert alert-success" role="status"><?= e($success) ?></div><?php endif ?>
<?php if(!$manager->ready()): ?>
<div class="alert alert-info">Specific-service management is awaiting its database upgrade. Existing services remain available through the current workflow.</div>
<?php include __DIR__.'/footer.php';return;endif;
$policies=['practical_experience'=>'Verified relevant experience, portfolio, references or training. TESDA certification is optional.','technical_competency'=>'Relevant certification or equivalent documented technical competency where permitted. A self-declaration alone is insufficient.','professional_authorization'=>'Applicable professional authorization and technical competency. Restricted pending external legal validation.'];
$policyLabel=static function(array $s)use($policies):string{$tradePol=WorkerSpecificServiceManagement::regulatedCompetencyPolicy($s);if($tradePol!==null&&($s['qualification_class']??'')==='technical_competency'){return 'Requires verified TESDA '.$tradePol['label'].'. Self-declarations and unrelated trades are not accepted.';}return $policies[$s['qualification_class']]??'';};
$referenceLabel=static function(array $s):string{return ($s['reference_status']==='pending_reference'||$s['reference_price_lower']===null||$s['reference_price_upper']===null)?'Price range not set':'₱'.number_format((float)$s['reference_price_lower'],2).'–₱'.number_format((float)$s['reference_price_upper'],2).' / '.$s['reference_price_unit'];};

if($specificServiceMode==='worker'):
    include __DIR__.'/specific_service_worker_page.php';
elseif($specificServiceMode==='review'):
$apps=$pdo->query('SELECT ws.*,s.name,s.service_code,s.qualification_class,s.authorization_validation_status,s.scope_limitations,u.name AS worker_name,u.is_verified,u.is_active AS account_active,u.email_verified_at FROM worker_specific_services ws JOIN service_catalog s ON s.id=ws.service_id JOIN worker_profiles wp ON wp.id=ws.worker_id JOIN users u ON u.id=wp.user_id ORDER BY ws.approval_status=\'pending_review\' DESC,u.name ASC,ws.updated_at DESC')->fetchAll();
$revCounts = ['pending_review' => 0, 'approved' => 0, 'other' => 0];
$byWorker = [];
foreach ($apps as $ar) {
    if ($ar['approval_status'] === 'pending_review') $revCounts['pending_review']++;
    elseif ($ar['approval_status'] === 'approved') $revCounts['approved']++;
    else $revCounts['other']++;
    $wid = (int)$ar['worker_id'];
    if (!isset($byWorker[$wid])) {
        $byWorker[$wid] = [
            'worker_id' => $wid,
            'worker_name' => $ar['worker_name'],
            'is_verified' => (int)$ar['is_verified'],
            'account_active' => (int)$ar['account_active'],
            'email_verified_at' => $ar['email_verified_at'],
            'pending_count' => 0,
            'apps' => [],
        ];
    }
    if ($ar['approval_status'] === 'pending_review') $byWorker[$wid]['pending_count']++;
    $byWorker[$wid]['apps'][] = $ar;
}
?>
<style>
.admin-worker-group{padding:1.1rem;margin-bottom:1rem;border:1px solid var(--border);}
.admin-worker-group-header{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:.75rem;padding-bottom:.75rem;margin-bottom:.75rem;border-bottom:1px solid var(--border);}
</style>
<div class="card" style="padding:1rem;margin-bottom:1rem;display:flex;flex-wrap:wrap;gap:.65rem;align-items:center;justify-content:space-between;">
  <div style="display:flex;flex-wrap:wrap;gap:.4rem;align-items:center;" role="group" aria-label="Filter applications by status">
    <button type="button" class="btn btn-sm btn-primary admin-rev-filter-btn" data-filter="all">All (<?= count($apps) ?>)</button>
    <button type="button" class="btn btn-sm btn-ghost admin-rev-filter-btn" data-filter="pending_review" style="border:1px solid var(--border);">Pending Review (<?= $revCounts['pending_review'] ?>)</button>
    <button type="button" class="btn btn-sm btn-ghost admin-rev-filter-btn" data-filter="approved" style="border:1px solid var(--border);">Approved (<?= $revCounts['approved'] ?>)</button>
    <button type="button" class="btn btn-sm btn-ghost admin-rev-filter-btn" data-filter="other" style="border:1px solid var(--border);">Rejected / Restricted (<?= $revCounts['other'] ?>)</button>
  </div>
  <input type="search" id="adminRevSearch" class="form-control" style="max-width:260px;" placeholder="Filter by worker or service..." autocomplete="off">
</div>

<?php if(!$apps): ?>
  <div class="card" style="padding:1.5rem;text-align:center;color:var(--text-muted);">No specific-service applications have been submitted yet.</div>
<?php endif; ?>

<?php foreach($byWorker as $wg): ?>
<section class="card admin-worker-group" data-worker-group>
  <div class="admin-worker-group-header">
    <div>
      <strong style="font-size:1.05rem;"><?= e($wg['worker_name']) ?></strong>
      <div style="font-size:.82rem;color:var(--text-secondary);margin-top:.15rem;">
        Gov ID: <?= $wg['is_verified'] ? 'Approved' : 'Not approved' ?> ·
        Account: <?= $wg['account_active'] ? 'Active' : 'Inactive' ?> ·
        Email: <?= $wg['email_verified_at'] ? 'Verified' : 'Unverified' ?>
      </div>
    </div>
    <div style="display:flex;gap:.4rem;flex-wrap:wrap;">
      <?php if($wg['pending_count'] > 0): ?><span class="badge badge-warning"><?= $wg['pending_count'] ?> Pending</span><?php endif ?>
      <span class="badge badge-neutral"><?= count($wg['apps']) ?> Application<?= count($wg['apps']) === 1 ? '' : 's' ?></span>
    </div>
  </div>

  <?php foreach($wg['apps'] as $a):
    $aBadge = $a['approval_status']==='approved'?'badge-success':($a['approval_status']==='pending_review'?'badge-warning':'badge-danger');
    $revBucket = $a['approval_status']==='pending_review' ? 'pending_review' : ($a['approval_status']==='approved' ? 'approved' : 'other');
  ?>
  <details class="card" data-rev-status="<?= e($revBucket) ?>" data-rev-text="<?= e(strtolower($wg['worker_name'].' '.$a['name'].' '.$a['approval_status'])) ?>" style="padding:.9rem 1rem;margin-bottom:.65rem;"<?= $a['approval_status']==='pending_review'?' open':'' ?>>
    <summary style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;cursor:pointer;">
      <span><strong><?= e($a['name']) ?></strong> — ₱<?= number_format((float)$a['starting_price'],2) ?>/<?= e($a['starting_price_unit']) ?></span>
      <span class="badge <?= $aBadge ?>"><?= e(ucwords(str_replace('_',' ',$a['approval_status']))) ?></span>
    </summary>
    <div style="margin-top:.75rem;font-size:.9rem;">
      <p style="margin:0 0 .35rem;"><?= e($policyLabel($a)) ?></p>
      <p style="margin:0 0 .35rem;"><strong>Scope:</strong> <?= e($a['scope_limitations']) ?></p>
      <p style="margin:0 0 .35rem;"><strong>Evidence summary:</strong> <?= e($a['evidence_summary']) ?></p>
      <p style="margin:0 0 .35rem;"><strong>Previous decision:</strong> <?= e($a['review_notes']??'None') ?></p>
      <p style="margin:0 0 .65rem;"><strong>Runtime status:</strong> <?= e($manager->eligibility((int)$a['worker_id'],(int)$a['service_id'])['reason']) ?></p>
      <form method="post" style="display:grid;gap:.65rem;margin-top:.5rem;">
        <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
        <input type="hidden" name="worker_id" value="<?= (int)$a['worker_id'] ?>">
        <input type="hidden" name="service_id" value="<?= (int)$a['service_id'] ?>">
        <?php $q=$pdo->prepare('SELECT wc.* FROM worker_specific_service_credentials e JOIN worker_certifications wc ON wc.id=e.certification_id AND wc.worker_id=e.worker_id WHERE e.worker_id=? AND e.service_id=?'); $q->execute([$a['worker_id'],$a['service_id']]); foreach($q->fetchAll() as $c): ?>
          <p style="margin:0;"><a href="<?= e(BASE_URL) ?>/api/serve_document.php?type=certification&amp;id=<?= (int)$c['id'] ?>" target="_blank" rel="noopener"><?= e($c['cert_name']) ?></a> — <?= e($c['status']) ?>; issued <?= e($c['issued_date']??'not recorded') ?>; expires <?= e($c['expiry_date']??'not recorded') ?></p>
          <label>Explain why this verified document establishes the required competency for this service (leave blank to exclude)
            <textarea class="form-control" name="relevance[<?= (int)$c['id'] ?>]" maxlength="2000"></textarea>
          </label>
        <?php endforeach ?>
        <p style="margin:0;"><a href="?type=certification">Review pending trade credentials first</a></p>
        <label>Decision reason<textarea class="form-control" name="reason" required maxlength="2000"></textarea></label>
        <label>Decision
          <select class="form-control" name="decision">
            <option value="rejected">Reject / request correction</option>
            <option value="suspended">Restrict service</option>
            <?php if(!WorkerSpecificServiceManagement::isServiceRestrictedForRollout($pdo,$a)&&$a['approval_status']==='pending_review'): ?>
              <option value="approved">Approve service application</option>
            <?php endif ?>
          </select>
        </label>
        <div><button class="btn btn-primary" type="submit">Record service decision</button></div>
      </form>
    </div>
  </details>
  <?php endforeach ?>
</section>
<?php endforeach ?>
<script>
(() => {
  const btns = document.querySelectorAll('.admin-rev-filter-btn');
  const search = document.getElementById('adminRevSearch');
  let active = 'all';
  function applyAdminFilter() {
    const q = (search?.value || '').trim().toLowerCase();
    document.querySelectorAll('[data-worker-group]').forEach(group => {
      let visibleApps = 0;
      group.querySelectorAll('details[data-rev-status]').forEach(app => {
        const st = app.dataset.revStatus;
        const txt = app.dataset.revText || '';
        const show = (active === 'all' || st === active) && (!q || txt.includes(q));
        app.hidden = !show;
        if (show) visibleApps++;
      });
      group.hidden = visibleApps === 0;
    });
  }
  btns.forEach(btn => btn.addEventListener('click', () => {
    active = btn.dataset.filter || 'all';
    btns.forEach(b => {
      const on = b === btn;
      b.classList.toggle('btn-primary', on);
      b.classList.toggle('btn-ghost', !on);
      b.style.border = on ? 'none' : '1px solid var(--border)';
    });
    applyAdminFilter();
  }));
  search?.addEventListener('input', applyAdminFilter);
})();
</script>
<?php else:
$refRows = $pdo->query('SELECT s.*, c.name AS category_name FROM service_catalog s JOIN categories c ON c.id=s.category_id WHERE s.is_active=1 AND s.available_for_new_bookings=1 AND c.is_active=1 ORDER BY s.category_id,s.id')->fetchAll();
$refCounts = ['validated' => 0, 'preliminary_unvalidated' => 0, 'pending_reference' => 0];
foreach ($refRows as $rr) { $refCounts[$rr['reference_status']] = ($refCounts[$rr['reference_status']] ?? 0) + 1; }
?>
<div class="card" style="padding:1rem;margin-bottom:1rem;display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;">
  <span class="badge badge-success"><?= (int)$refCounts['validated'] ?> Published</span>
  <span class="badge badge-warning"><?= (int)$refCounts['preliminary_unvalidated'] ?> Preliminary</span>
  <span class="badge badge-neutral"><?= (int)$refCounts['pending_reference'] ?> Not Set</span>
</div>
<?php $lastRefCat = null; foreach($refRows as $s): if($lastRefCat !== $s['category_name']): $lastRefCat = $s['category_name']; ?><h2 style="margin:1.25rem 0 .65rem;font-size:1.15rem;"><?= e($lastRefCat) ?></h2><?php endif;
$rCls = $s['reference_status']==='validated'?'badge-success':($s['reference_status']==='preliminary_unvalidated'?'badge-warning':'badge-neutral');
$rBadgeLabel = $s['reference_status']==='validated'?'Published':($s['reference_status']==='preliminary_unvalidated'?'Preliminary':'Not set');
?>
<details class="card" style="padding:1rem;margin-bottom:.75rem"><summary style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;cursor:pointer;"><strong><?= e($s['name']) ?></strong><span style="display:inline-flex;align-items:center;gap:.5rem;font-variant-numeric:tabular-nums;"><span style="font-size:.85rem;color:var(--text-secondary);"><?= e($referenceLabel($s)) ?></span><span class="badge <?= $rCls ?>"><?= e($rBadgeLabel) ?></span></span></summary>
<form method="post" style="display:grid;gap:.75rem;margin-top:.85rem;"><input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>"><input type="hidden" name="service_id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="reference_status" value="validated"><input type="hidden" name="reference_price_unit" value="<?= e($s['reference_price_unit']) ?>">
<div class="form-grid-2">
  <div class="form-group"><label for="refMin<?= (int)$s['id'] ?>">Minimum Price (₱)</label><input id="refMin<?= (int)$s['id'] ?>" class="form-control" type="number" step="0.01" min="0.01" name="reference_price_lower" value="<?= e($s['reference_price_lower']??'') ?>" required></div>
  <div class="form-group"><label for="refMax<?= (int)$s['id'] ?>">Maximum Price (₱)</label><input id="refMax<?= (int)$s['id'] ?>" class="form-control" type="number" step="0.01" min="0.01" name="reference_price_upper" value="<?= e($s['reference_price_upper']??'') ?>" required></div>
</div>
<p style="margin:0;font-size:.85rem;color:var(--text-secondary);">Pricing unit: <strong><?= e($s['reference_price_unit']) ?></strong> · Workers must set their starting prices and labor quotes within this range.</p><div><button class="btn btn-primary" type="submit">Save Price Range</button></div></form></details>
<?php endforeach;endif;
include __DIR__.'/footer.php';
