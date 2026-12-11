<?php
declare(strict_types=1);

/** Compact dual-blind review panel for specific-quote customer/worker interfaces. */
function renderSpecificQuoteReviewPanel(PDO $pdo, array $booking, string $role, int $userId, string $redirectTo): void {
    if (($booking['booking_model'] ?? 'legacy_hourly') !== 'specific_quote'
        || !SpecificQuoteTravelService::enabled($pdo)
        || !SpecificQuoteReviewService::schemaReady($pdo)) {
        return;
    }
    $bid = (int)$booking['id'];
    $state = SpecificQuoteReviewService::visibleForParticipant($pdo, $bid, $role, $userId);
    if (!$state['eligible']) {
        return;
    }
    $own = $state['own'];
    $counter = $state['counterparty'];
    $cpLabel = $role === 'customer' ? 'Worker' : 'Customer';
    $ratingDescriptors = [1 => 'Terrible', 2 => 'Poor', 3 => 'Okay', 4 => 'Good', 5 => 'Excellent'];
    $currentRating = $own ? (int)$own['rating'] : 0;
    if (!isset($ratingDescriptors[$currentRating])) {
        $currentRating = 0;
    }
    $ratingGroupId = 'specific-review-rating-' . $bid . '-' . $role;
    $feedbackId = 'specific-review-feedback-' . $bid . '-' . $role;
?>
    <section class="specific-review-panel" aria-labelledby="<?= e($ratingGroupId) ?>-title">
      <header class="specific-review-panel__header">
        <span class="specific-review-panel__icon" aria-hidden="true"><?= svgIcon('star', 19) ?></span>
        <div class="specific-review-panel__heading">
          <h3 id="<?= e($ratingGroupId) ?>-title">Two-Way Rating &amp; Review</h3>
          <p>Booking #<?= $bid ?></p>
        </div>
      </header>

      <div class="specific-review-notice" role="note">
        <span class="specific-review-notice__icon" aria-hidden="true"><?= svgIcon('alert', 18) ?></span>
        <p>Reviews stay hidden until both parties submit or the 7-day window closes.</p>
      </div>

      <?php if ($state['can_submit'] || $state['can_edit']): ?>
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" class="specific-review-form" data-specific-review-form>
          <input type="hidden" name="action" value="submit_specific_review">
          <input type="hidden" name="id" value="<?= $bid ?>">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <input type="hidden" name="redirect_to" value="<?= e($redirectTo) ?>">
          <fieldset class="specific-review-rating">
            <legend id="<?= e($ratingGroupId) ?>-label">
              Your rating <span class="specific-review-required">Required</span>
            </legend>
            <div class="specific-review-rating__controls">
              <div id="<?= e($ratingGroupId) ?>" class="specific-review-stars" role="radiogroup" aria-labelledby="<?= e($ratingGroupId) ?>-label" aria-describedby="<?= e($ratingGroupId) ?>-help">
                <?php for ($s = 1; $s <= 5; $s++): ?>
                <button
                  type="button"
                  class="specific-review-star<?= $s <= $currentRating ? ' is-highlighted' : '' ?>"
                  role="radio"
                  aria-label="<?= $s ?> star<?= $s === 1 ? '' : 's' ?> — <?= e($ratingDescriptors[$s]) ?>"
                  aria-checked="<?= $currentRating === $s ? 'true' : 'false' ?>"
                  tabindex="<?= $currentRating === $s || ($currentRating === 0 && $s === 1) ? '0' : '-1' ?>"
                  data-rating-option="<?= $s ?>"
                ><?= svgIcon('star', 25) ?></button>
                <?php endfor; ?>
              </div>
              <span class="specific-review-rating__descriptor" data-rating-descriptor aria-live="polite" aria-atomic="true">
                <?= $currentRating > 0 ? number_format($currentRating, 1, '.', '') . ' — ' . e($ratingDescriptors[$currentRating]) : 'Choose a rating' ?>
              </span>
            </div>
            <input type="hidden" name="rating" value="<?= $currentRating > 0 ? $currentRating : '' ?>" required data-rating-value>
            <p class="specific-review-rating__help" id="<?= e($ratingGroupId) ?>-help">Select one to rate your experience.</p>
            <p class="specific-review-error" role="alert" data-rating-error hidden></p>
          </fieldset>

          <div class="specific-review-feedback">
            <label for="<?= e($feedbackId) ?>">Feedback <span>Optional</span></label>
            <textarea id="<?= e($feedbackId) ?>" class="form-control" name="comment" maxlength="2000" rows="3" placeholder="Describe your experience in detail…"><?= e((string)($own['comment'] ?? '')) ?></textarea>
            <div class="specific-review-feedback__meta">
              <span>Share what went well or what could be improved.</span>
              <span class="specific-review-feedback__count" data-feedback-count aria-live="polite"></span>
            </div>
          </div>

          <button type="submit" class="btn btn-primary specific-review-submit">
            <?= svgIcon('star', 18) ?>
            <?= $state['can_edit'] ? 'Update Review Before Publication' : 'Submit Review' ?>
          </button>
        </form>
      <?php elseif ($own): ?>
        <div class="specific-review-result">
          <h4>Your Review</h4>
          <p class="specific-review-result__rating">
            <?= number_format((int)$own['rating'], 1, '.', '') ?> — <?= e($ratingDescriptors[(int)$own['rating']] ?? 'Rated') ?>
          </p>
          <?php if (!empty($own['comment'])): ?><p><?= e((string)$own['comment']) ?></p><?php endif; ?>
        </div>
      <?php elseif ($state['deadline_expired']): ?>
        <p class="specific-review-closed" role="status">
          <span class="specific-review-status__icon" aria-hidden="true"><?= svgIcon('alert', 18) ?></span>
          <span>The 7-day review window has closed without your submission.</span>
        </p>
      <?php endif; ?>

      <?php if ($own && (int)$own['is_published'] === 0): ?>
        <div class="specific-review-status" role="status">
          <span class="specific-review-status__icon" aria-hidden="true"><?= svgIcon('alert', 18) ?></span>
          <span>Your review is saved privately. It will be published when the <?= strtolower($cpLabel) ?> submits or after the 7-day deadline (<?= e((string)$state['deadline_at']) ?>).</span>
        </div>
      <?php elseif (!$own && $state['counterparty_submitted'] && !$counter): ?>
        <div class="specific-review-status" role="status">
          <span class="specific-review-status__icon" aria-hidden="true"><?= svgIcon('alert', 18) ?></span>
          <span>The <?= strtolower($cpLabel) ?> has submitted a review. Submit yours before <?= e((string)$state['deadline_at']) ?> to reveal both immediately.</span>
        </div>
      <?php endif; ?>

      <?php if ($counter): ?>
        <div class="specific-review-result">
          <h4><?= e($cpLabel) ?> Review <span>Published</span></h4>
          <p class="specific-review-result__rating">
            <?= number_format((int)$counter['rating'], 1, '.', '') ?> — <?= e($ratingDescriptors[(int)$counter['rating']] ?? 'Rated') ?>
          </p>
          <?php if (!empty($counter['comment'])): ?><p><?= e((string)$counter['comment']) ?></p><?php endif; ?>
        </div>
      <?php endif; ?>
    </section>
    <script src="<?= BASE_URL ?>/assets/js/specific_review_panel.js?v=<?= filemtime(__DIR__ . '/../assets/js/specific_review_panel.js') ?>" defer></script>
<?php
}
