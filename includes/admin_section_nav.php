<?php
/** Shared secondary navigation for the six-item Administrator shell. */
require_once __DIR__ . '/admin_queue_counts.php';

if (!function_exists('adminSectionNav')) {
    function adminSectionNav(string $selected): void {
        $counts = [];
        try {
            $counts = getAdminQueueCounts(getDB());
        } catch (Throwable $e) {
            $counts = [];
        }
        $items = [
            'identity' => ['Identity', '/admin/verifications.php?type=verification', (int)($counts['identity'] ?? 0)],
            'credentials' => ['Credentials', '/admin/verifications.php?type=certification', (int)($counts['credentials'] ?? 0)],
            'services' => ['Service applications', '/admin/verifications.php?specific_services=1', (int)($counts['service_apps'] ?? 0)],
            'portfolio' => ['Portfolio', '/admin/portfolio.php', (int)($counts['portfolio'] ?? 0)],
            'complaints' => ['Complaints & disputes', '/admin/complaints.php', (int)($counts['complaints'] ?? 0)],
            'accountability' => ['Accountability', '/admin/accountability.php', (int)($counts['accountability_pending'] ?? 0) + (int)($counts['settlements_pending'] ?? 0)],
            'moderation' => ['Moderation', '/admin/reviews.php', (int)($counts['review_reports'] ?? 0)],
            'accounts' => ['Account requests', '/admin/account_deletion_requests.php', (int)($counts['account_deletions'] ?? 0)],
        ];
        echo '<nav class="admin-section-nav" role="tablist" aria-label="Review Queue sections">';
        foreach ($items as $key => [$label, $path, $badgeCount]) {
            $active = $key === $selected;
            $badgeHtml = $badgeCount > 0
                ? ' <span class="badge tabular-nums" style="margin-left:.35rem;font-size:.72rem;padding:.1rem .45rem;border-radius:9999px;font-variant-numeric:tabular-nums;' . ($active ? 'background:var(--bg-card);color:var(--color-primary-text);' : 'background:var(--color-primary-subtle);color:var(--color-primary-text);') . '">' . ($badgeCount > 99 ? '99+' : $badgeCount) . '</span>'
                : '';
            echo '<a data-async-tab role="tab" aria-selected="' . ($active ? 'true' : 'false') . '" class="admin-section-link' . ($active ? ' is-active' : '') . '" href="' . e(BASE_URL . $path) . '"' . ($active ? ' aria-current="page"' : '') . '>' . e($label) . $badgeHtml . '</a>';
        }
        echo '</nav>';
    }
}
