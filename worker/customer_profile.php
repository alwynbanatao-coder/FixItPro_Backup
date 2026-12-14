<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_WORKER);
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';

$worker = getCurrentUser();
$pdo = getDB();
$customerId = max(0, (int)($_GET['customer_id'] ?? 0));
$returnToDashboard = ($_GET['return_to'] ?? '') === 'dashboard';
$backUrl = $returnToDashboard ? '/worker/dashboard.php' : '/worker/reports.php#completed-jobs';

// Keep this profile private to workers who have a booking with this customer.
$profileStmt = $pdo->prepare("SELECT u.id, u.name FROM users u
    WHERE u.id=? AND u.role='customer'
      AND EXISTS (SELECT 1 FROM bookings b WHERE b.customer_id=u.id AND b.worker_id=?)");
$profileStmt->execute([$customerId, (int)$worker['id']]);
$customer = $profileStmt->fetch(PDO::FETCH_ASSOC);
if (!$customer) {
    http_response_code(404);
    $customer = null;
}

$reviews = [];
$rating = ['average' => null, 'count' => 0];
if ($customer && SpecificQuoteReviewService::schemaReady($pdo)) {
    $scopeSql = BookingPricing::serviceScopeSql('b', 'c');
    $reviewFilter = "r.customer_id=? AND r.reviewer_role='worker'
          AND r.is_hidden=0 AND r.is_published=1";
    $ratingStmt = $pdo->prepare("SELECT COUNT(*) AS review_count, AVG(r.rating) AS average
        FROM reviews r JOIN bookings b ON b.id=r.booking_id AND b.customer_id=r.customer_id
        WHERE {$reviewFilter}");
    $ratingStmt->execute([$customerId]);
    $rating = $ratingStmt->fetch(PDO::FETCH_ASSOC) ?: $rating;
    $reviewStmt = $pdo->prepare("SELECT r.rating, r.comment,
            COALESCE(r.published_at, b.updated_at) AS reviewed_at,
            {$scopeSql} AS service_name
        FROM reviews r
        JOIN bookings b ON b.id=r.booking_id AND b.customer_id=r.customer_id
        LEFT JOIN categories c ON c.id=b.category_id
        WHERE {$reviewFilter}
        ORDER BY COALESCE(r.published_at, b.updated_at) DESC, r.id DESC
        LIMIT 50");
    $reviewStmt->execute([$customerId]);
    $reviews = $reviewStmt->fetchAll(PDO::FETCH_ASSOC);
    $rating['count'] = (int)($rating['review_count'] ?? 0);
    $rating['average'] = $rating['average'] !== null ? (float)$rating['average'] : null;
}

$pageTitle = 'Customer Profile';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header worker-customer-profile-header">
  <div>
    <a class="btn btn-ghost btn-sm" href="<?= e(BASE_URL . $backUrl) ?>">Back</a>
    <h1>Customer profile</h1>
    <p>Ratings shared by workers after completed bookings.</p>
  </div>
</div>

<?php if (!$customer): ?>
  <section class="card worker-customer-profile-empty" role="status">
    <h2>Profile unavailable</h2>
    <p>This customer profile is only available to workers who have a booking with them.</p>
  </section>
<?php else: ?>
  <section class="worker-customer-profile" aria-label="Customer rating profile">
    <section class="worker-customer-profile-summary" aria-labelledby="customerProfileName">
      <div class="worker-customer-profile-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr(trim((string)$customer['name']), 0, 1))) ?></div>
      <div class="worker-customer-profile-identity">
        <h2 id="customerProfileName"><?= e($customer['name']) ?></h2>
        <p>Ratings from work completed or resolved through FixItPro</p>
      </div>
      <div class="worker-customer-profile-score" aria-label="Customer rating summary">
        <?php if ($rating['count'] > 0): ?>
          <div class="worker-customer-profile-score__value">
            <?= svgIcon('star', 20) ?>
            <strong><?= number_format((float)$rating['average'], 1) ?></strong>
            <span>out of 5</span>
          </div>
          <p><?= (int)$rating['count'] ?> worker <?= $rating['count'] === 1 ? 'review' : 'reviews' ?></p>
        <?php else: ?>
          <strong class="worker-customer-profile-score__new">No ratings yet</strong>
          <p>Reviews appear after workers submit them.</p>
        <?php endif; ?>
      </div>
    </section>

    <section class="worker-customer-profile-reviews" aria-labelledby="customerReviewsTitle">
      <div class="worker-customer-profile-section-heading">
        <h2 id="customerReviewsTitle">Worker feedback</h2>
        <?php if ($rating['count'] > 0): ?><span><?= (int)$rating['count'] ?></span><?php endif; ?>
      </div>
      <?php if (!$reviews): ?>
        <div class="worker-customer-profile-empty">
          <h3>No published reviews yet</h3>
          <p>Reviews from workers will appear here after a completed booking.</p>
        </div>
      <?php else: ?>
        <div class="worker-customer-review-list">
          <?php foreach ($reviews as $review): ?>
            <article class="worker-customer-review-item">
              <div class="worker-customer-review-item__meta">
                <div>
                  <strong><?= renderStarRating((int)$review['rating'], 5, 15) ?></strong>
                  <span><?= (int)$review['rating'] ?> / 5</span>
                </div>
                <time datetime="<?= e(date('c', strtotime((string)$review['reviewed_at']))) ?>"><?= e(date('M j, Y', strtotime((string)$review['reviewed_at']))) ?></time>
              </div>
              <p class="worker-customer-review-item__service"><?= e($review['service_name'] ?: 'Completed service') ?></p>
              <?php if (!empty($review['comment'])): ?>
                <p class="worker-customer-review-item__comment"><?= e((string)$review['comment']) ?></p>
              <?php else: ?>
                <p class="worker-customer-review-item__comment is-empty">No written feedback was provided.</p>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <p class="worker-customer-profile-note">The average includes published, non-hidden worker ratings after work completion was confirmed or resolved. The latest 50 reviews are shown. Customer contact details and service addresses are not shown here.</p>
    </section>
  </section>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
