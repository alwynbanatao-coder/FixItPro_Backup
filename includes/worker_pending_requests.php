<?php
require_once __DIR__ . '/classes/AppointmentValidator.php';
require_once __DIR__ . '/classes/BookingCancellation.php';
require_once __DIR__ . '/booking_schedule.php';

/** Shared, read-only queue. Filter eligibility before ordering; never limit before filtering. */
function getWorkerPendingRequests(PDO $pdo, int $workerId): array {
    $hours = (int)(defined('BOOKING_REQUEST_EXPIRY_HOURS') ? BOOKING_REQUEST_EXPIRY_HOURS : 24);
    $deadline = "COALESCE(b.pending_expires_at, LEAST(DATE_ADD(b.created_at, INTERVAL $hours HOUR), b.scheduled_at))";
    $scopeSql = BookingPricing::serviceScopeSql('b', 'c');
    $stmt = $pdo->prepare("
        SELECT b.*, {$scopeSql} AS cat_name, c.icon AS cat_icon,
               u.name AS customer_name, u.phone AS customer_phone,
               wp.service_lat AS public_service_lat, wp.service_lng AS public_service_lng,
               $deadline AS request_deadline
        FROM bookings b
        JOIN users u ON u.id=b.customer_id AND u.is_active=1
        LEFT JOIN categories c ON c.id=b.category_id AND c.is_active=1
        JOIN users w ON w.id=b.worker_id AND w.is_active=1 AND w.role='worker'
          AND w.is_verified=1 AND w.email_verified_at IS NOT NULL
        JOIN worker_profiles wp ON wp.user_id=w.id
        WHERE b.worker_id=? AND b.status='pending' AND $deadline > ?
        ORDER BY request_deadline ASC, b.id ASC
    ");
    $stmt->execute([$workerId, date('Y-m-d H:i:s')]);
    $requests = array_values(array_filter($stmt->fetchAll(), static fn(array $b): bool => !AppointmentValidator::isPendingRequestExpired($b)));
    $acknowledged = [];
    foreach ($requests as &$booking) {
        $version = $booking['cancellation_policy_version'] ?? null;
        $booking['policy_ack_required'] = $version !== null
            && !($acknowledged[$version] ??= BookingCancellation::workerAcknowledged($pdo, $workerId, $version));
    }
    unset($booking);
    return $requests;
}

function dispatchRequestData(array $booking, ?int $now = null, array $scheduleData = []): array {
    $now = $now ?? time();
    $deadline = AppointmentValidator::pendingRequestDeadline($booking);
    return [
        'id'=>(int)$booking['id'], 'customer_name'=>$booking['customer_name'],
        'customer_phone'=>$booking['customer_phone'] ?? '',
        'service_name'=>$booking['cat_name'], 'service_icon'=>$booking['cat_icon'],
        'scheduled_time'=>date('M d, Y · g:i A', strtotime($booking['scheduled_at'])),
        'scheduled_at'=>$booking['scheduled_at'], 'address'=>$booking['address'],
        'submitted_at'=>date(DATE_ATOM, strtotime($booking['created_at'])),
        'approx_distance_km'=>workerOfferDistance($booking),
        'lat'=>$booking['lat'] === null ? null : (float)$booking['lat'],
        'lng'=>$booking['lng'] === null ? null : (float)$booking['lng'],
        'notes'=>$booking['notes'] ?? '', 'is_advance_booking'=>(bool)$booking['is_advance_booking'],
        'estimated_fee'=>isset($booking['estimated_labor_cost']) ? (float)$booking['estimated_labor_cost']
            : (isset($booking['total_price']) ? (float)$booking['total_price'] : null),
        'estimated_duration_hours'=>$booking['estimated_duration_hours'],
        'schedule_breakdown_html'=>renderBookingMultiDaySchedule($booking, $scheduleData),
        'policy_ack_version'=>empty($booking['policy_ack_required']) ? null : $booking['cancellation_policy_version'],
        'expires_at'=>$deadline === null ? null : date(DATE_ATOM, $deadline),
        'remaining_seconds'=>max(0, ($deadline ?? $now)-$now),
    ];
}

/** Approximation from the worker's public service pin to a confirmed destination. */
function workerOfferDistance(array $booking): ?float {
    $raw = [$booking['lat'] ?? null, $booking['lng'] ?? null, $booking['public_service_lat'] ?? null, $booking['public_service_lng'] ?? null];
    if (empty($booking['destination_confirmed']) || count(array_filter($raw, 'is_numeric')) !== 4) return null;
    $values = array_map('floatval', $raw);
    if (count(array_filter($values, 'is_finite')) !== 4) return null;
    if (abs($values[0]) > 90 || abs($values[2]) > 90 || abs($values[1]) > 180 || abs($values[3]) > 180) return null;
    return round(AppointmentValidator::haversine($values[0],$values[1],$values[2],$values[3]), 1);
}

function renderWorkerRequestList(array $pendingBookings, array $scheduleDataById = []): string {
    ob_start();
    require __DIR__ . '/worker_request_list.php';
    return ob_get_clean();
}
