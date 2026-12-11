<?php if (empty($onboarding['ready']) || !empty($onboarding['pending_certifications'])):
  $totalSetupSteps = count($onboarding['items'] ?? []);
  $doneSetupSteps = count(array_filter($onboarding['items'] ?? [], static fn($i) => !empty($i['done'])));
?>
<section class="card mb-3" id="workerOnboarding" aria-labelledby="onboardingTitle">
  <div class="setup-summary" style="display:flex;align-items:center;justify-content:space-between;gap:.65rem;flex-wrap:wrap;">
    <h2 id="onboardingTitle" style="margin:0;"><?= $onboarding['ready'] ? 'Your worker setup is complete' : 'Finish setting up your worker account' ?></h2>
    <span class="badge <?= $onboarding['ready'] ? 'badge-success' : 'badge-warning' ?> tabular-nums"><?= $doneSetupSteps ?> of <?= $totalSetupSteps ?> complete</span>
  </div>
  <?php if (!$onboarding['ready']):
    $nextSetupItem = null;
    foreach ($onboarding['items'] as $setupItem) { if (!$setupItem['done']) { $nextSetupItem = $setupItem; break; } }
    if ($nextSetupItem): ?>
    <p style="margin:.75rem 0 .5rem"><strong>Next step: <?= e($nextSetupItem['label']) ?></strong> — <?= e($nextSetupItem['detail']) ?></p>
    <?php if ($nextSetupItem['url'] === '/resend-verification.php'): ?>
    <form method="POST" action="<?= e(BASE_URL) ?>/resend-verification.php" style="margin:0;">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <button type="submit" class="btn btn-primary">Resend verification email</button>
    </form>
    <?php else: ?>
    <a class="btn btn-primary" href="<?= e(BASE_URL.$nextSetupItem['url']) ?>"><?= $nextSetupItem['label'] === 'Administrator approval' ? 'Check review status' : 'Continue setup →' ?></a>
    <?php endif; ?>
  <?php endif; endif; ?>
  <details class="setup-checklist">
    <summary><?= $onboarding['ready'] ? 'Review setup' : 'View all setup requirements' ?></summary>
    <p style="color:var(--text-secondary);font-size:.875rem">Requests also depend on your services, appointment schedule and online or advance-booking preferences.</p>
    <ul>
      <?php foreach ($onboarding['items'] as $item): ?>
      <li>
        <strong><?= $item['done'] ? 'Complete: ' : 'Required: ' ?><?= e($item['label']) ?></strong>
        <small><?= e($item['detail']) ?></small>
        <?php if (!$item['done'] || $item['label'] !== 'Email verified'): ?>
          <?php if ($item['url'] === '/resend-verification.php'): ?>
          <form method="POST" action="<?= e(BASE_URL) ?>/resend-verification.php" style="display:inline;margin:0;">
            <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
            <button type="submit" class="btn btn-ghost btn-sm">Resend email</button>
          </form>
          <?php else: ?>
          <a href="<?= e(BASE_URL.$item['url']) ?>"><?= $item['done'] ? 'Review' : ($item['label'] === 'Administrator approval' ? 'Check review status' : 'Continue') ?></a>
          <?php endif; ?>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
  </details>
  <?php if ($onboarding['pending_certifications']): ?><p style="font-size:.875rem;margin:.5rem 0 0;">Certification submissions awaiting review: <strong class="tabular-nums"><?= (int)$onboarding['pending_certifications'] ?></strong>. <a href="<?= BASE_URL ?>/worker/profile.php?specific_services=1#category-credentials">View submissions</a></p><?php endif; ?>
</section>
<?php endif; ?>
