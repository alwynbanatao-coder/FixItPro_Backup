<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/booking_reviews.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteTravelService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
require_once __DIR__ . '/../includes/specific_review_panel.php';
requireLogin(ROLE_CUSTOMER);
$user = getCurrentUser();
$pdo  = getDB();

$bookingId = (int)($_GET['booking_id'] ?? 0);
$error = '';
$reviewModal = ($_GET['modal'] ?? '') === '1';
$jsonReviewRequest = $_SERVER['REQUEST_METHOD'] === 'POST'
    && str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
header('Cache-Control: no-store, private');

// Fetch booking
$scopeSql = BookingPricing::serviceScopeSql('b', 'c');
$stmt = $pdo->prepare("
    SELECT b.*, {$scopeSql} AS cat_name, c.icon AS cat_icon,
           u.name AS worker_name, u.id AS worker_user_id
    FROM bookings b
    LEFT JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.worker_id = u.id
    WHERE b.id = ? AND b.customer_id = ? AND (b.status = 'completed' OR b.booking_model = 'specific_quote')
");
$stmt->execute([$bookingId, $user['id']]);
$booking = $stmt->fetch();

// Check already reviewed
$alreadyReviewed = false;
if ($booking) {
    $chk = $pdo->prepare('SELECT id FROM reviews WHERE booking_id=?' . (SpecificQuoteReviewService::schemaReady($pdo) ? " AND reviewer_role='customer'" : ''));
    $chk->execute([$bookingId]);
    $alreadyReviewed = (bool)$chk->fetch();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $created = false;
    $reviewErrorStatus = 422;
    if ($booking && !$alreadyReviewed) {
        try {
            $created = submitBookingReview($pdo, (int)$user['id'], $bookingId, $_POST);
            if (!$jsonReviewRequest) {
                flash('success', $created ? 'Review submitted! Thank you.' : 'You have already submitted a review for this booking.');
                redirect('/customer/history.php');
            }
        } catch (InvalidArgumentException | DomainException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Booking review submission failed: ' . $exception->getMessage());
            $error = 'Could not save your review. Please try again.';
            $reviewErrorStatus = 500;
        }
    }
    if ($jsonReviewRequest) {
        header('Content-Type: application/json; charset=utf-8');
        if (!$booking || $error !== '') {
            http_response_code(!$booking ? 404 : $reviewErrorStatus);
            echo json_encode(['success'=>false, 'error'=>$error ?: 'Booking not found or not eligible for review.']);
        } else {
            echo json_encode([
                'success'=>true,
                'booking_id'=>$bookingId,
                'created'=>$created,
                'message'=>$created ? 'Review submitted! Thank you.' : 'You have already submitted a review for this booking. Thank you for your feedback!',
            ]);
        }
        exit;
    }
}

$pageTitle = 'Rate & Review';
$extraHead = '<link rel="stylesheet" href="' . e(BASE_URL) . '/assets/css/customer_phase2b.css?v=1">';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header review-page-header">
  <div style="display:flex;align-items:center;gap:0.75rem;">
    <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-ghost btn-sm" aria-label="Go back">← Back</a>
    <div><h1 style="margin:0;">Rate &amp; Review</h1><p style="margin:0;">Share your experience with this worker.</p></div>
  </div>
</div>

<?php if (!$booking): ?>
<div class="card" style="max-width:560px;padding:2rem;text-align:center;">
  <p style="color:var(--text-muted);margin-bottom:1.5rem;">Booking not found or not eligible for review.</p>
  <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-primary">Back to Booking History</a>
</div>
<?php elseif (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote'): ?>
<div class="card" style="max-width:600px;padding:1.5rem;">
  <?php if (SpecificQuoteTravelService::enabled($pdo) && SpecificQuoteReviewService::schemaReady($pdo) && SpecificQuoteReviewService::eligibilityForBooking($pdo, (int)$booking['id'])['eligible']): ?>
    <?php renderSpecificQuoteReviewPanel($pdo, $booking, 'customer', (int)$user['id'], '/customer/reviews.php?booking_id=' . (int)$booking['id']); ?>
  <?php else: ?>
    <p style="color:var(--text-muted);margin-bottom:1.25rem;">This booking is not eligible for review.</p>
  <?php endif; ?>
  <div style="margin-top:1rem;display:flex;gap:.5rem;flex-wrap:wrap;">
    <a href="<?= BASE_URL ?>/customer/tracking.php?id=<?= (int)$booking['id'] ?>" class="btn btn-ghost">Open Booking Details</a>
    <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-primary">Back to Booking History</a>
  </div>
</div>
<?php elseif ($alreadyReviewed): ?>
<div class="card" id="reviewAlreadySubmitted" data-booking-id="<?= $bookingId ?>" style="max-width:560px;padding:2rem;text-align:center;">
  <p style="color:var(--text-muted);margin-bottom:1.5rem;">You have already submitted a review for this booking. Thank you for your feedback!</p>
  <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-primary">Back to Booking History</a>
</div>
<?php else: ?>

<div class="review-content review-content--premium">
  <!-- Booking Summary -->
  <div class="card review-booking-summary mb-3">
    <div class="review-booking-summary__icon" aria-hidden="true">
      <span><?= getCategoryIconSvg($booking['cat_icon'] ?? $booking['cat_name'], 26) ?></span>
    </div>
    <div class="review-booking-summary__content">
      <div>
        <p class="review-booking-summary__label">Completed booking #<?= (int)$booking['id'] ?></p>
        <h2><?= e($booking['cat_name']) ?></h2>
        <p>With <strong><?= e($booking['worker_name']) ?></strong><span aria-hidden="true"> · </span><?= e(date('M j, Y', strtotime($booking['scheduled_at']))) ?></p>
      </div>
    </div>
  </div>

  <?php if ($error): ?><div class="alert alert-danger" role="alert" aria-live="polite"><?= e($error) ?></div><?php endif; ?>

  <div class="card review-form-card">
    <form method="POST" action="" <?= $reviewModal ? '' : 'data-loading' ?> id="reviewForm">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <input type="hidden" name="booking_id" value="<?= $bookingId ?>">

      <div class="review-form-intro">
        <h2>How was your experience?</h2>
        <p>Your category ratings make up the overall score. Your review helps this worker and future customers.</p>
      </div>

      <?php foreach ([
          ['name' => 'punctuality_rating', 'label' => 'Punctuality', 'desc' => 'Was the worker on time?'],
          ['name' => 'quality_rating', 'label' => 'Quality of Work', 'desc' => 'Was the work done well?'],
          ['name' => 'communication_rating', 'label' => 'Communication', 'desc' => 'Was the worker clear and responsive?'],
      ] as $field): ?>
      <fieldset class="form-group review-rating-group">
        <legend><?= e($field['label']) ?></legend>
        <p class="form-text"><?= e($field['desc']) ?></p>
        <div class="star-row" data-name="<?= $field['name'] ?>">
          <?php for ($i = 1; $i <= 5; $i++): ?>
          <label style="cursor:pointer;line-height:1;color:var(--text-muted);transition:color .15s" class="star-label" data-value="<?= $i ?>">
            <?= svgIcon('star', 28) ?>
            <input type="radio" name="<?= $field['name'] ?>" value="<?= $i ?>" aria-label="<?= $i ?> out of 5" required>
          </label>
          <?php endfor; ?>
        </div>
      </fieldset>
      <?php endforeach; ?>

      <!-- Overall Rating Display (auto-computed) -->
      <div id="overallDisplay" class="review-overall-summary" style="display:none">
        <div class="review-overall-summary__copy"><span>Overall rating</span><small>Average of your three scores</small></div>
        <div class="review-overall-summary__score">
          <span id="overallStarsDisplay" aria-hidden="true"></span>
          <span id="overallValue"></span>
        </div>
        <span id="overallLabel" class="review-overall-summary__label"></span>
      </div>

      <div class="form-group">
        <label for="comment">Your Review</label>
        <textarea id="comment" name="comment" class="form-control" rows="3"
                  placeholder="Describe your experience in detail…"></textarea>
      </div>

      <div class="review-submit-row">
      <button type="submit" class="btn btn-primary btn-full btn-lg" id="submitBtn" disabled>
        <?= svgIcon('star', 18) ?> Submit Review
      </button>
      </div>
      <p id="reviewSubmitError" class="review-submit-error" role="alert" tabindex="-1" hidden></p>
    </form>
    <section id="reviewSubmitSuccess" tabindex="-1" role="status" hidden>
      <h2>Review confirmed</h2>
      <p id="reviewSubmitMessage"></p>
      <button type="button" class="btn btn-primary" id="reviewDone">Done</button>
    </section>
  </div>
</div>
<?php endif; ?>

<script>
const labels = ['Terrible', 'Poor', 'Okay', 'Good', 'Excellent!'];
const starRows = document.querySelectorAll('.star-row');
const ratings = { punctuality_rating: 0, quality_rating: 0, communication_rating: 0 };

starRows.forEach(row => {
  const name = row.dataset.name;
  const stars = row.querySelectorAll('.star-label');

  stars.forEach((star, idx) => {
    star.addEventListener('mouseover', () => highlightRow(stars, idx));
    star.addEventListener('mouseout', () => {
      ratings[name] ? highlightRow(stars, ratings[name] - 1) : clearRow(stars);
    });
    star.querySelector('input').addEventListener('change', event => {
      ratings[name] = Number(event.target.value);
      highlightRow(stars, idx);
      updateOverall();
    });
  });
});

function highlightRow(stars, n) {
  stars.forEach((s, i) => s.style.color = i <= n ? 'var(--color-warning)' : 'var(--text-muted)');
}
function clearRow(stars) {
  stars.forEach(s => s.style.color = 'var(--text-muted)');
}

function updateOverall() {
  const p = ratings.punctuality_rating;
  const q = ratings.quality_rating;
  const c = ratings.communication_rating;
  const filled = (p > 0 ? 1 : 0) + (q > 0 ? 1 : 0) + (c > 0 ? 1 : 0);

  const display = document.getElementById('overallDisplay');
  const submitBtn = document.getElementById('submitBtn');

  if (filled === 3) {
    const avg = (p + q + c) / 3;
    const rounded = Math.round(avg);
    const starSvg = '<?= svgIcon("star", 22) ?>';
    let starsHtml = '';
    for (let i = 1; i <= 5; i++) {
      starsHtml += '<span style="color:' + (i <= rounded ? 'var(--color-warning)' : 'var(--text-muted)') + '">' + starSvg + '</span>';
    }
    document.getElementById('overallStarsDisplay').innerHTML = starsHtml;
    document.getElementById('overallValue').textContent = avg.toFixed(1);
    document.getElementById('overallLabel').textContent = labels[rounded - 1];
    display.style.display = 'grid';
    submitBtn.disabled = reviewSubmitting || reviewConfirmed;
  } else {
    display.style.display = 'none';
    submitBtn.disabled = true;
  }
}

// The existing form submits through the same controller inside the customer modal.
const reviewInModal = <?= json_encode($reviewModal) ?> && window.parent !== window;
const reviewForm = document.getElementById('reviewForm');
let reviewSubmitting = false;
let reviewConfirmed = false;
let reviewRequest = null;
let reviewClosed = false;

function announceReview(bookingId) {
  window.parent.postMessage({type:'fixitpro:review-confirmed', bookingId}, location.origin);
}

if (reviewInModal && document.getElementById('reviewAlreadySubmitted')) {
  announceReview(Number(document.getElementById('reviewAlreadySubmitted').dataset.bookingId));
}
if (reviewInModal && reviewForm) {
  reviewForm.addEventListener('submit', async event => {
    event.preventDefault();
    if (reviewSubmitting || reviewConfirmed || !reviewForm.reportValidity()) return;
    reviewSubmitting = true;
    const submit = document.getElementById('submitBtn');
    const error = document.getElementById('reviewSubmitError');
    const originalLabel = submit.innerHTML;
    submit.disabled = true;
    submit.textContent = 'Submitting review…';
    reviewForm.setAttribute('aria-busy', 'true');
    error.hidden = true;
    const controller = reviewRequest = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 15000);
    try {
      const response = await fetch(location.href, {
        method:'POST', credentials:'same-origin', cache:'no-store',
        headers:{Accept:'application/json'}, body:new FormData(reviewForm), signal:controller.signal,
      });
      if (reviewClosed) return;
      if (response.status === 401 || response.status === 403) throw new Error('Your session could not be confirmed. Close this window and sign in again.');
      const result = await response.json();
      if (reviewClosed) return;
      if (!response.ok || result.success !== true) throw new Error(result.error || 'Could not save your review. Please try again.');
      const bookingId = Number(reviewForm.elements.booking_id.value);
      if (result.booking_id !== bookingId) throw new Error('The review response could not be confirmed. Please try again.');
      reviewConfirmed = true;
      reviewForm.hidden = true;
      document.getElementById('reviewSubmitMessage').textContent = result.message;
      const confirmation = document.getElementById('reviewSubmitSuccess');
      confirmation.hidden = false;
      confirmation.focus();
      announceReview(bookingId);
    } catch (exception) {
      if (reviewClosed) return;
      error.textContent = exception instanceof SyntaxError || exception.name === 'AbortError' || exception instanceof TypeError
        ? 'Your review could not be confirmed. Check your connection and try again. If it was saved, retrying will confirm the existing review.'
        : exception.message;
      error.hidden = false;
      error.focus();
    } finally {
      clearTimeout(timeout);
      if (reviewRequest === controller) reviewRequest = null;
      reviewSubmitting = false;
      reviewForm.removeAttribute('aria-busy');
      submit.innerHTML = originalLabel;
      submit.disabled = reviewClosed || reviewConfirmed;
    }
  });
  document.getElementById('reviewDone').addEventListener('click', () => {
    window.parent.postMessage({type:'fixitpro:review-close'}, location.origin);
  });
}
window.addEventListener('pagehide', () => { reviewClosed = true; reviewRequest?.abort(); }, {once:true});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
