<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/messaging.php';
$role = $_SESSION['user_role'] ?? null;
$currentPath = $_SERVER['PHP_SELF'] ?? '';
$chatUnreadCount = 0;
$adminQueueTotal = 0;
if (in_array($role, [ROLE_CUSTOMER, ROLE_WORKER], true) && !empty($_SESSION['user_id'])) {
    $sidebarPdo = isset($pdo) && $pdo instanceof PDO ? $pdo : getDB();
    $chatUnreadCount = getUnreadChatMessageCount($sidebarPdo, (int)$_SESSION['user_id']);
} elseif ($role === ROLE_ADMIN && !empty($_SESSION['user_id'])) {
    require_once __DIR__ . '/admin_queue_counts.php';
    $sidebarPdo = isset($pdo) && $pdo instanceof PDO ? $pdo : getDB();
    $adminQueueTotal = (int)(getAdminQueueCounts($sidebarPdo)['total_review_queue'] ?? 0);
}
$chatUnreadLabel = $chatUnreadCount > 99 ? '99+' : (string)$chatUnreadCount;
$chatBadgeHtml = '<span class="nav-badge" data-chat-unread-badge' . ($chatUnreadCount > 0 ? '' : ' hidden') . ' aria-label="' . $chatUnreadCount . ' unread messages">' . $chatUnreadLabel . '</span>';
$adminQueueLabel = $adminQueueTotal > 99 ? '99+' : (string)$adminQueueTotal;
$adminQueueBadgeHtml = $adminQueueTotal > 0 ? '<span class="nav-badge tabular-nums" style="border-radius:9999px;font-variant-numeric:tabular-nums;" aria-label="' . $adminQueueTotal . ' pending review items">' . $adminQueueLabel . '</span>' : '';

if (!function_exists('navItem')) {
    function navItem(string $href, string $icon, string $label, string $currentPath, array $extraActivePaths = [], string $badgeHtml = ''): string {
        $hrefPath = parse_url($href, PHP_URL_PATH) ?? $href;
        $hrefQuery = parse_url($href, PHP_URL_QUERY) ?? '';
        $isCurrentPath = rtrim($currentPath, '/') === rtrim($hrefPath, '/');
        $isCurrentPage = $isCurrentPath && empty(parse_url($href, PHP_URL_FRAGMENT));
        if ($isCurrentPath) {
            if ($hrefQuery !== '') {
                parse_str($hrefQuery, $expectedParams);
                foreach ($expectedParams as $k => $v) {
                    if ((string)($_GET[$k] ?? '') !== (string)$v) {
                        $isCurrentPage = false;
                        break;
                    }
                }
            } elseif (isset($_GET['specific_services'])) {
                $isCurrentPage = false;
            }
        }
        $isActive = $isCurrentPage;
        if (!$isActive && !empty($extraActivePaths)) {
            foreach ($extraActivePaths as $extra) {
                $extraPath = parse_url($extra, PHP_URL_PATH) ?? $extra;
                if (rtrim($currentPath, '/') === rtrim($extraPath, '/')) {
                    $isActive = true;
                    break;
                }
            }
        }
        $active = $isActive ? 'active' : '';
        $current = $isCurrentPage ? ' aria-current="page"' : '';
        return "<li><a href=\"$href\" class=\"nav-item $active\"$current><span class=\"nav-icon\">$icon</span><span class=\"nav-label\">$label</span>$badgeHtml</a></li>";
    }
}
?>
<aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <a href="<?= BASE_URL ?>/" class="nav-logo">
            <img class="brand-logo-original" src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" decoding="async" fetchpriority="high">
        </a>
        <button type="button" class="sidebar-close" id="sidebarClose" aria-label="Close sidebar"><?= svgIcon('x-mark', 18) ?></button>
    </div>

    <nav class="sidebar-nav" aria-label="Main navigation">
        <ul>
        <?php $sidebarSpecificQuote = isset($pdo) && BookingPricing::specificQuoteEnabled($pdo); ?>
        <?php if ($role === ROLE_CUSTOMER): ?>
            <?= navItem(BASE_URL . '/customer/dashboard.php', svgIcon('home', 18), 'Home', $currentPath) ?>
            <?= navItem(BASE_URL . '/customer/' . ($sidebarSpecificQuote ? 'discover.php' : 'book.php'), svgIcon('search', 18), 'Book a service', $currentPath) ?>
            <?= navItem(BASE_URL . '/customer/history.php', svgIcon('clipboard', 18), 'Bookings', $currentPath, [BASE_URL . '/quotation_requests.php', BASE_URL . '/customer/tracking.php', BASE_URL . '/customer/reviews.php']) ?>
            <?= navItem(BASE_URL . '/chat.php', svgIcon('message', 18), 'Chat', $currentPath, [], $chatBadgeHtml) ?>
            <?= navItem(BASE_URL . '/customer/profile.php', svgIcon('user', 18), 'Account', $currentPath) ?>
        <?php elseif ($role === ROLE_WORKER): ?>
            <?= navItem(BASE_URL . '/worker/dashboard.php', svgIcon('home', 18), 'Home', $currentPath) ?>
            <?php if ($sidebarSpecificQuote): ?>
            <?= navItem(BASE_URL . '/quotation_requests.php', svgIcon('document', 18), 'Requests', $currentPath) ?>
            <?php endif; ?>
            <?= navItem(BASE_URL . '/chat.php', svgIcon('message', 18), 'Chat', $currentPath, [], $chatBadgeHtml) ?>
            <?= navItem(BASE_URL . '/worker/calendar.php', svgIcon('calendar', 18), 'Schedule', $currentPath) ?>
            <?php if ($sidebarSpecificQuote): ?>
            <?= navItem(BASE_URL . '/worker/profile.php?specific_services=1', svgIcon('wrench', 18), 'Services & pricing', $currentPath) ?>
            <?php endif; ?>
            <?= navItem(BASE_URL . '/worker/reports.php', svgIcon('chart', 18), 'Reports & earnings', $currentPath, [BASE_URL . '/worker/reviews.php']) ?>
            <?= navItem(BASE_URL . '/worker/profile.php', svgIcon('user', 18), 'Account', $currentPath, [BASE_URL . '/worker/verification.php']) ?>
        <?php elseif ($role === ROLE_ADMIN): ?>
            <?= navItem(BASE_URL . '/admin/dashboard.php', svgIcon('home', 18), 'Overview', $currentPath) ?>
            <?= navItem(BASE_URL . '/admin/verifications.php', svgIcon('shield', 18), 'Review Queue', $currentPath, [BASE_URL . '/admin/verifications.php?specific_services=1', BASE_URL . '/admin/complaints.php', BASE_URL . '/admin/reviews.php', BASE_URL . '/admin/accountability.php', BASE_URL . '/admin/account_deletion_requests.php', BASE_URL . '/admin/portfolio.php'], $adminQueueBadgeHtml) ?>
            <?= navItem(BASE_URL . '/admin/bookings.php', svgIcon('clipboard', 18), 'Bookings', $currentPath) ?>
            <?= navItem(BASE_URL . '/admin/users.php', svgIcon('users', 18), 'People', $currentPath) ?>
            <?= navItem(BASE_URL . '/admin/categories.php', svgIcon('wrench', 18), 'Services', $currentPath, [BASE_URL . '/admin/categories.php?specific_services=1']) ?>
            <?= navItem(BASE_URL . '/admin/reports.php', svgIcon('chart', 18), 'Reports', $currentPath) ?>
        <?php endif; ?>
        </ul>
    </nav>

    <div class="sidebar-footer">
        <a href="<?= BASE_URL ?>/logout.php" class="nav-item logout-nav">
            <span class="nav-icon"><?= svgIcon('door', 18) ?></span>
            <span class="nav-label">Logout</span>
        </a>
    </div>
</aside>
<div class="sidebar-overlay" id="sidebarOverlay"></div>
