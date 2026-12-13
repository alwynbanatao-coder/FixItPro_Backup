<?php
/**
 * FixItPro — Shared Audited Administrator Enforcement Actions
 *
 * Explicit, admin-initiated account actions (never automatic on complaint filing).
 * Every action validates role boundaries, updates live state inside a transaction,
 * writes an immutable entry to admin_audit_logs, and sends an in-app notification.
 */

require_once __DIR__ . '/audit.php';

/**
 * Insert a deduplicated in-app notification for an affected user.
 */
function adminEnforcementNotify(PDO $pdo, int $userId, string $title, string $message, string $type = 'system', ?string $dedupeKey = null): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO notifications (user_id, title, message, type, dedupe_key)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE id = id'
    );
    $stmt->execute([$userId, $title, $message, $type, $dedupeKey]);
}

/**
 * Fetch and lock a non-admin target user for enforcement.
 */
function adminEnforcementFetchTarget(PDO $pdo, int $targetUserId): array
{
    if ($targetUserId <= 0) {
        throw new InvalidArgumentException('Target user ID is required.');
    }
    $stmt = $pdo->prepare(
        'SELECT u.id, u.name, u.email, u.role, u.is_active, u.is_verified, u.booking_restricted_until,
                wp.is_available AS worker_is_available
         FROM users u
         LEFT JOIN worker_profiles wp ON wp.user_id = u.id
         WHERE u.id = ?
         FOR UPDATE'
    );
    $stmt->execute([$targetUserId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        throw new DomainException('Target account was not found.');
    }
    if (($user['role'] ?? '') === 'admin') {
        throw new DomainException('Administrator accounts cannot be modified through enforcement actions.');
    }
    return $user;
}

/**
 * Suspend (is_active = 0) or restore (is_active = 1) a customer or worker account.
 * Suspending a worker also sets worker_profiles.is_available = 0.
 */
function adminSuspendOrRestoreAccount(
    PDO $pdo,
    int $adminId,
    int $targetUserId,
    bool $suspend,
    string $reason,
    ?int $complaintId = null
): array {
    $reason = trim($reason);
    if ($suspend && strlen($reason) < 5) {
        throw new InvalidArgumentException('Please provide a clear rationale (at least 5 characters) before suspending an account.');
    }
    if (!$suspend && $reason === '') {
        $reason = 'Administrator restored account access.';
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $target = adminEnforcementFetchTarget($pdo, $targetUserId);
        $newActive = $suspend ? 0 : 1;

        $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ? AND role <> "admin"')
            ->execute([$newActive, $targetUserId]);

        $workerOfflineApplied = false;
        if ($suspend && $target['role'] === 'worker') {
            $pdo->prepare('UPDATE worker_profiles SET is_available = 0 WHERE user_id = ?')
                ->execute([$targetUserId]);
            $workerOfflineApplied = true;
        }

        $auditReason = $complaintId ? "[Complaint #{$complaintId}] {$reason}" : $reason;
        $actionKey = $suspend ? 'account.suspended' : 'account.restored';
        recordAdminAudit(
            $pdo,
            $adminId,
            $actionKey,
            'user',
            $targetUserId,
            $auditReason,
            [
                'is_active' => (int)$target['is_active'],
                'worker_is_available' => $target['worker_is_available'] !== null ? (int)$target['worker_is_available'] : null,
            ],
            [
                'is_active' => $newActive,
                'worker_is_available' => $workerOfflineApplied ? 0 : ($target['worker_is_available'] !== null ? (int)$target['worker_is_available'] : null),
                'complaint_id' => $complaintId,
            ]
        );

        $notifTitle = $suspend ? 'Account suspended by administrator' : 'Account access restored';
        $notifMessage = $suspend
            ? "Your FixItPro account has been suspended by an administrator. Reason: {$reason}"
            : "Your FixItPro account access has been restored by an administrator. Note: {$reason}";
        adminEnforcementNotify($pdo, $targetUserId, $notifTitle, $notifMessage, 'system', null);

        if ($ownTx) {
            $pdo->commit();
        }
        return [
            'user_id' => $targetUserId,
            'name' => $target['name'],
            'role' => $target['role'],
            'is_active' => $newActive,
        ];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Manually restrict a customer's booking privileges for 3, 7, 14, or 30 days.
 */
function adminRestrictCustomerBooking(
    PDO $pdo,
    int $adminId,
    int $targetUserId,
    int $days,
    string $reason,
    ?int $complaintId = null
): array {
    if (!in_array($days, [3, 7, 14, 30], true)) {
        throw new InvalidArgumentException('Choose a valid restriction duration (3, 7, 14, or 30 days).');
    }
    return adminApplyCustomerBookingRestriction($pdo, $adminId, $targetUserId, $days, null, $reason, $complaintId);
}

/**
 * Apply a customer booking restriction until a specific future local datetime.
 */
function adminRestrictCustomerBookingUntil(
    PDO $pdo,
    int $adminId,
    int $targetUserId,
    DateTimeImmutable $until,
    string $reason,
    ?int $complaintId = null
): array {
    if ($until <= new DateTimeImmutable('now', $until->getTimezone())) {
        throw new InvalidArgumentException('Choose a restriction expiry in the future.');
    }
    return adminApplyCustomerBookingRestriction($pdo, $adminId, $targetUserId, null, $until, $reason, $complaintId);
}

function adminApplyCustomerBookingRestriction(
    PDO $pdo,
    int $adminId,
    int $targetUserId,
    ?int $days,
    ?DateTimeImmutable $untilDate,
    string $reason,
    ?int $complaintId
): array {
    $reason = trim($reason);
    if (strlen($reason) < 5) {
        throw new InvalidArgumentException('Please provide a clear rationale (at least 5 characters) for the booking restriction.');
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $target = adminEnforcementFetchTarget($pdo, $targetUserId);
        if ($target['role'] !== 'customer') {
            throw new DomainException('Booking privilege restrictions apply to customer accounts only.');
        }

        if ($days !== null) {
            $pdo->prepare('UPDATE users SET booking_restricted_until=DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id=? AND role="customer"')
                ->execute([$days, $targetUserId]);
        } else {
            if ($untilDate === null) {
                throw new LogicException('A restriction expiry is required.');
            }
            $pdo->prepare('UPDATE users SET booking_restricted_until=? WHERE id=? AND role="customer"')
                ->execute([$untilDate->format('Y-m-d H:i:s'), $targetUserId]);
        }

        $untilStmt = $pdo->prepare('SELECT booking_restricted_until FROM users WHERE id=?');
        $untilStmt->execute([$targetUserId]);
        $until = (string)$untilStmt->fetchColumn();
        $auditReason = $complaintId ? "[Complaint #{$complaintId}] {$reason}" : $reason;
        $afterState = ['booking_restricted_until' => $until, 'complaint_id' => $complaintId];
        if ($days !== null) {
            $afterState['days'] = $days;
        }
        recordAdminAudit(
            $pdo,
            $adminId,
            'user.restrict_booking_manual',
            'user',
            $targetUserId,
            $auditReason,
            ['booking_restricted_until' => $target['booking_restricted_until']],
            $afterState
        );

        $untilLabel = $until !== '' ? date('M d, Y, g:i A', strtotime($until)) : 'the selected expiry';
        $durationLabel = $days !== null ? " for {$days} days" : '';
        adminEnforcementNotify(
            $pdo,
            $targetUserId,
            'Booking privileges temporarily restricted',
            "An administrator has restricted new bookings on your account{$durationLabel} (until {$untilLabel}). Reason: {$reason}",
            'complaint',
            null
        );

        if ($ownTx) {
            $pdo->commit();
        }
        $result = ['user_id' => $targetUserId, 'name' => $target['name'], 'booking_restricted_until' => $until];
        if ($days !== null) {
            $result['days'] = $days;
        }
        return $result;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Lift an active customer booking restriction, log an audit entry, and notify the customer.
 */
function adminLiftCustomerBookingRestriction(
    PDO $pdo,
    int $adminId,
    int $targetUserId,
    string $reason = 'Administrator lifted booking restriction.',
    ?int $complaintId = null
): array {
    $reason = trim($reason) !== '' ? trim($reason) : 'Administrator lifted booking restriction.';

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $target = adminEnforcementFetchTarget($pdo, $targetUserId);
        if ($target['role'] !== 'customer') {
            throw new DomainException('Only customer accounts carry booking restrictions.');
        }

        $pdo->prepare('UPDATE users SET booking_restricted_until = NULL WHERE id = ? AND role = "customer"')
            ->execute([$targetUserId]);

        $auditReason = $complaintId ? "[Complaint #{$complaintId}] {$reason}" : $reason;
        recordAdminAudit(
            $pdo,
            $adminId,
            'user.lift_restriction',
            'user',
            $targetUserId,
            $auditReason,
            ['booking_restricted_until' => $target['booking_restricted_until']],
            ['booking_restricted_until' => null, 'complaint_id' => $complaintId]
        );

        adminEnforcementNotify(
            $pdo,
            $targetUserId,
            'Booking privileges restored',
            "An administrator has lifted the booking restriction on your account. You may now request services again.",
            'complaint',
            null
        );

        if ($ownTx) {
            $pdo->commit();
        }
        return [
            'user_id' => $targetUserId,
            'name' => $target['name'],
        ];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Force an online worker offline (worker_profiles.is_available = 0) during an investigation.
 */
function adminForceWorkerOffline(
    PDO $pdo,
    int $adminId,
    int $targetUserId,
    string $reason,
    ?int $complaintId = null
): array {
    $reason = trim($reason);
    if (strlen($reason) < 5) {
        throw new InvalidArgumentException('Please provide a clear rationale (at least 5 characters) before setting a worker offline.');
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $target = adminEnforcementFetchTarget($pdo, $targetUserId);
        if ($target['role'] !== 'worker') {
            throw new DomainException('Force-offline control applies to worker accounts only.');
        }

        $pdo->prepare('UPDATE worker_profiles SET is_available = 0 WHERE user_id = ?')
            ->execute([$targetUserId]);

        $auditReason = $complaintId ? "[Complaint #{$complaintId}] {$reason}" : $reason;
        recordAdminAudit(
            $pdo,
            $adminId,
            'worker.forced_offline',
            'user',
            $targetUserId,
            $auditReason,
            ['is_available' => $target['worker_is_available'] !== null ? (int)$target['worker_is_available'] : 0],
            ['is_available' => 0, 'complaint_id' => $complaintId]
        );

        adminEnforcementNotify(
            $pdo,
            $targetUserId,
            'Availability set to offline by administrator',
            "An administrator has set your worker availability to offline pending review. Reason: {$reason}",
            'complaint',
            null
        );

        if ($ownTx) {
            $pdo->commit();
        }
        return [
            'user_id' => $targetUserId,
            'name' => $target['name'],
        ];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Issue an audited formal warning notification to a customer or worker.
 */
function adminIssueFormalWarning(
    PDO $pdo,
    int $adminId,
    int $targetUserId,
    string $reason,
    ?int $complaintId = null,
    ?int $bookingId = null
): array {
    $reason = trim($reason);
    if (strlen($reason) < 5) {
        throw new InvalidArgumentException('Please enter a warning message of at least 5 characters.');
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $target = adminEnforcementFetchTarget($pdo, $targetUserId);
        $prefix = $complaintId ? "[Complaint #{$complaintId}] " : ($bookingId ? "[Booking #{$bookingId}] " : '');
        $auditReason = $prefix . $reason;

        recordAdminAudit(
            $pdo,
            $adminId,
            'user.formal_warning',
            'user',
            $targetUserId,
            $auditReason,
            null,
            ['complaint_id' => $complaintId, 'booking_id' => $bookingId, 'warning' => $reason]
        );

        $contextRef = $complaintId ? " regarding Complaint #{$complaintId}" : ($bookingId ? " regarding Booking #{$bookingId}" : '');
        adminEnforcementNotify(
            $pdo,
            $targetUserId,
            'Formal platform warning',
            "An administrator issued a formal warning{$contextRef}: {$reason}",
            'complaint',
            null
        );

        if ($ownTx) {
            $pdo->commit();
        }
        return [
            'user_id' => $targetUserId,
            'name' => $target['name'],
            'role' => $target['role'],
        ];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
