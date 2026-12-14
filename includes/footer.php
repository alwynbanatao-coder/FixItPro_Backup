<?php
require_once __DIR__ . '/auth.php';
$role = getCurrentUser()['role'] ?? null;
?>
<?php if (((!empty($trackingModal) || !empty($reviewModal)) && $role === ROLE_CUSTOMER) || (!empty($embeddedChat))): ?>
    </main><!-- /.tracking-embedded-content -->
<?php elseif ($role): ?>
    </main><!-- /.dashboard-main -->
</div><!-- /.dashboard-wrapper -->

<!-- ── Mobile Bottom Navigation Bar (Airbnb / TaskRabbit Style) ── -->
<?php
$currentScript = $_SERVER['PHP_SELF'] ?? '';
$isCustomer = ($role === ROLE_CUSTOMER);
$isWorker = ($role === ROLE_WORKER);
$isAdmin = ($role === ROLE_ADMIN);

$isCustomerHistoryActive = str_ends_with($currentScript, 'history.php')
  || str_ends_with($currentScript, 'quotation_requests.php')
  || str_ends_with($currentScript, 'tracking.php')
  || str_ends_with($currentScript, 'reviews.php');

$isWorkerHomeActive = str_ends_with($currentScript, 'dashboard.php');
$isWorkerReportsActive = str_ends_with($currentScript, 'reports.php')
  || str_ends_with($currentScript, 'reviews.php');

$isAdminBookingsActive = str_ends_with($currentScript, 'bookings.php');
$isAdminReviewActive = in_array(basename($currentScript), ['verifications.php','complaints.php','accountability.php','account_deletion_requests.php','portfolio.php','reviews.php'], true);
$isChatNavActive = str_ends_with($currentScript, 'chat.php');
$mobileChatUnread = 0;
if (($isCustomer || $isWorker) && !empty($_SESSION['user_id'])) {
  require_once __DIR__ . '/messaging.php';
  $footerPdo = isset($pdo) && $pdo instanceof PDO ? $pdo : getDB();
  $mobileChatUnread = getUnreadChatMessageCount($footerPdo, (int)$_SESSION['user_id']);
}
$mobileChatBadge = '<span class="mobile-bottom-badge" data-chat-unread-badge' . ($mobileChatUnread > 0 ? '' : ' hidden') . '>' . ($mobileChatUnread > 99 ? '99+' : (string)$mobileChatUnread) . '</span>';
?>
<nav class="mobile-bottom-nav" aria-label="Mobile navigation">
  <?php if ($isCustomer): ?>
    <a href="<?= BASE_URL ?>/customer/dashboard.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'dashboard.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'dashboard.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('home', 20) ?></span>
      <span>Home</span>
    </a>
    <a href="<?= BASE_URL ?>/customer/history.php" class="mobile-bottom-item <?= $isCustomerHistoryActive ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'history.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('clipboard', 20) ?></span>
      <span>Bookings</span>
    </a>
    <?php $footerSpecificQuote = isset($pdo) && BookingPricing::specificQuoteEnabled($pdo); ?>
    <?php $isBookNavActive = $footerSpecificQuote ? str_ends_with($currentScript, 'discover.php') : str_ends_with($currentScript, 'book.php'); ?>
    <a href="<?= BASE_URL ?>/customer/<?= $footerSpecificQuote ? 'discover.php' : 'book.php' ?>" class="mobile-bottom-item <?= $isBookNavActive ? 'active' : '' ?>" <?= $isBookNavActive ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('plus', 20) ?></span>
      <span>Book</span>
    </a>
    <a href="<?= BASE_URL ?>/chat.php" class="mobile-bottom-item <?= $isChatNavActive ? 'active' : '' ?>" <?= $isChatNavActive ? 'aria-current="page"' : '' ?> aria-label="<?= $mobileChatUnread > 0 ? 'Chat (' . $mobileChatUnread . ' unread)' : 'Chat' ?>">
      <span class="mobile-bottom-icon"><?= svgIcon('message', 20) ?><?= $mobileChatBadge ?></span>
      <span>Chat</span>
    </a>
    <a href="<?= BASE_URL ?>/customer/profile.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'profile.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'profile.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('user', 20) ?></span><span>Account</span>
    </a>
  <?php elseif ($isWorker): ?>
    <?php
      $footerWorkerQuotes = isset($pdo) && BookingPricing::specificQuoteEnabled($pdo);
      $isWorkerMoreActive = $isWorkerReportsActive
        || str_ends_with($currentScript, 'profile.php')
        || str_ends_with($currentScript, 'verification.php');
    ?>
    <a href="<?= BASE_URL ?>/worker/dashboard.php" class="mobile-bottom-item <?= $isWorkerHomeActive ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'dashboard.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('home', 20) ?></span>
      <span>Home</span>
    </a>
    <?php if ($footerWorkerQuotes): ?>
    <a href="<?= BASE_URL ?>/quotation_requests.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'quotation_requests.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'quotation_requests.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('document', 20) ?></span>
      <span>Requests</span>
    </a>
    <?php endif; ?>
    <a href="<?= BASE_URL ?>/chat.php" class="mobile-bottom-item <?= $isChatNavActive ? 'active' : '' ?>" <?= $isChatNavActive ? 'aria-current="page"' : '' ?> aria-label="<?= $mobileChatUnread > 0 ? 'Chat (' . $mobileChatUnread . ' unread)' : 'Chat' ?>">
      <span class="mobile-bottom-icon"><?= svgIcon('message', 20) ?><?= $mobileChatBadge ?></span>
      <span>Chat</span>
    </a>
    <a href="<?= BASE_URL ?>/worker/calendar.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'calendar.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'calendar.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('calendar', 20) ?></span>
      <span>Schedule</span>
    </a>
    <?php if ($footerWorkerQuotes): ?>
    <button type="button" class="mobile-bottom-item <?= $isWorkerMoreActive ? 'active' : '' ?>" id="mobileMenuBtn" aria-label="Open menu drawer">
      <span class="mobile-bottom-icon">
        <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
        </svg>
      </span>
      <span>Menu</span>
    </button>
    <?php else: ?>
    <a href="<?= BASE_URL ?>/worker/reports.php" class="mobile-bottom-item <?= $isWorkerReportsActive ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'reports.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('chart', 20) ?></span>
      <span>Reports</span>
    </a>
    <a href="<?= BASE_URL ?>/worker/profile.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'profile.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'profile.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('user', 20) ?></span>
      <span>Account</span>
    </a>
    <?php endif; ?>
  <?php elseif ($isAdmin): ?>
    <a href="<?= BASE_URL ?>/admin/dashboard.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'dashboard.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'dashboard.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('chart', 20) ?></span>
      <span>Overview</span>
    </a>
    <a href="<?= BASE_URL ?>/admin/verifications.php" class="mobile-bottom-item <?= $isAdminReviewActive ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'verifications.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('shield', 20) ?></span><span>Review</span>
    </a>
    <a href="<?= BASE_URL ?>/admin/bookings.php" class="mobile-bottom-item <?= $isAdminBookingsActive ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'bookings.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('clipboard', 20) ?></span>
      <span>Bookings</span>
    </a>
    <a href="<?= BASE_URL ?>/admin/users.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'users.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'users.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('users', 20) ?></span>
      <span>People</span>
    </a>
    <button type="button" class="mobile-bottom-item" id="mobileMenuBtn" aria-label="Open menu drawer">
      <span class="mobile-bottom-icon">
        <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
        </svg>
      </span>
      <span>Menu</span>
    </button>
  <?php endif; ?>
</nav>
<?php else: ?>
<!-- ── Public Footer ── -->
<footer class="site-footer">
    <div class="footer-container">
        <div class="footer-brand">
            <a href="<?= BASE_URL ?>/" class="nav-logo">
                <img class="brand-logo-original" src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" loading="lazy" decoding="async">
            </a>
            <p>Connecting customers with qualified local workers through transparent and convenient home-service booking in Bacolod City.</p>
        </div>
        <div class="footer-links">
            <div class="footer-col">
                <h4>Services</h4>
                <ul>
                    <li><a href="<?= BASE_URL ?>/#services">Explore services</a></li>
                </ul>
            </div>
            <div class="footer-col">
                <h4>Platform</h4>
                <ul>
                    <li><a href="<?= BASE_URL ?>/#services">All Services</a></li>
                    <li><a href="<?= BASE_URL ?>/#how-it-works">How It Works</a></li>
                    <li><a href="<?= BASE_URL ?>/#about">About FixItPro</a></li>
                    <li><a href="<?= BASE_URL ?>/register.php?role=worker">Become a Worker</a></li>
                </ul>
            </div>
            <div class="footer-col">
                <h4>Coverage</h4>
                <ul>
                    <li><span style="color:var(--text-muted);font-size:0.85rem;">Bacolod City, Negros Occidental</span></li>
                    <li><span style="color:var(--text-muted);font-size:0.85rem;">61 Barangays Supported</span></li>
                    <li><a href="<?= BASE_URL ?>/customer/<?= isset($pdo) && BookingPricing::specificQuoteEnabled($pdo) ? 'discover.php' : 'book.php' ?>" class="footer-availability-link">Check Availability →</a></li>
                </ul>
            </div>
            <div class="footer-col">
                <h4>Legal</h4>
                <ul>
                    <li><a href="<?= BASE_URL ?>/privacy.php">Privacy Policy</a></li>
                    <li><a href="<?= BASE_URL ?>/terms.php">Terms of Service</a></li>
                </ul>
            </div>
        </div>
    </div>
    <div class="footer-bottom">
        <p>&copy; <?= date('Y') ?> <?= SITE_NAME ?>. All rights reserved.</p>
    </div>
</footer>
<?php endif; ?>

<?php
// Pass any pending flash messages to JS as Swal toasts
$flashMessages = [];
foreach (['success','error','info','warning'] as $k) {
    $msg = $_SESSION['flash'][$k] ?? null;
    if ($msg) {
        $flashMessages[] = ['type' => $k, 'message' => $msg];
        unset($_SESSION['flash'][$k]);
    }
}
$queuedToasts = $_SESSION['flash_toasts'] ?? [];
unset($_SESSION['flash_toasts']);
if (is_array($queuedToasts)) {
    foreach ($queuedToasts as $toast) {
        if (is_array($toast) && in_array($toast['type'] ?? '', ['success','error','info','warning'], true) && is_string($toast['message'] ?? null)) {
            $flashMessages[] = ['type' => $toast['type'], 'message' => $toast['message']];
        }
    }
}
if ($flashMessages): ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const flashData = <?= json_encode($flashMessages) ?>;
    flashData.forEach(f => {
        if (window.FixItToast) window.FixItToast.show({type:f.type,title:({success:'Success',error:'Action failed',warning:'Please note',info:'Update'})[f.type] || 'Update',message:f.message});
    });
});
</script>
<?php endif; ?>
<script src="<?= BASE_URL ?>/assets/js/phase6_forms.js?v=<?= filemtime(__DIR__ . '/../assets/js/phase6_forms.js') ?>" defer></script>
</body>
</html>
