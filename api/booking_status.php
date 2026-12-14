<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/TravelEligibility.php';
require_once __DIR__ . '/../includes/classes/ActiveJobPolicy.php';
require_once __DIR__ . '/../includes/classes/BookingCancellation.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteTravelService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteSettlementService.php';
require_once __DIR__ . '/../includes/classes/PaymentAcknowledgmentService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
require_once __DIR__ . '/../includes/booking_lifecycle_fingerprint.php';
require_once __DIR__ . '/../includes/booking_lifecycle_stepper.php';
require_once __DIR__ . '/../includes/booking_errors.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

requireLogin();

$bookingId = filter_var($_GET['id'] ?? ($_POST['id'] ?? null), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]]);
if (!$bookingId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Booking ID is required.']);
    exit;
}

$pdo = getDB();
$currentUser = getCurrentUser();
$userId = (int)$currentUser['id'];
$role = (string)$currentUser['role'];
session_write_close();

try {
    $publishedReviewFilter = SpecificQuoteReviewService::publishedWorkerReviewSql($pdo, 'review_rows');
    $holdFields = BookingCancellation::trackingFields($pdo);
    $otherActive = ActiveJobPolicy::sql('other_booking', $pdo);
    $stmt = $pdo->prepare("SELECT b.*, $holdFields, cu.is_active AS customer_active,
        wu.is_active AS worker_active, wu.is_verified AS worker_verified, wu.email_verified_at,
        (SELECT COUNT(*) FROM reviews review_rows
            WHERE review_rows.worker_id=b.worker_id AND $publishedReviewFilter) AS review_count,
        EXISTS(SELECT 1 FROM booking_status_history bh
            WHERE bh.booking_id=b.id AND bh.to_status='cancelled'
              AND bh.reason LIKE '%unanswered-response SLA%') AS sla_expired,
        EXISTS(SELECT 1 FROM bookings other_booking WHERE other_booking.worker_id=b.worker_id
            AND other_booking.id<>b.id AND $otherActive) AS other_active
        FROM bookings b JOIN users cu ON cu.id=b.customer_id JOIN users wu ON wu.id=b.worker_id WHERE b.id=?");
    $stmt->execute([$bookingId]);
    $booking = $stmt->fetch();
} catch (Throwable $exception) {
    bookingErrorResponse($exception, 'location');
    jsonResponse(['success'=>false,'state'=>'tracking_unavailable'], 503);
}

if (!$booking) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Booking not found.']);
    exit;
}

// Authorization check: customer, worker, or admin
$isAdmin = ($role === 'admin' || (defined('ROLE_ADMIN') && $role === ROLE_ADMIN));
if (!$isAdmin && (int)$booking['customer_id'] !== $userId && (int)$booking['worker_id'] !== $userId) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access denied.']);
    exit;
}

$displayStatus = (string)$booking['status'];
if ($displayStatus === 'cancelled' && !empty($booking['sla_expired'])) $displayStatus = 'expired';
$statusLabel = ucwords(str_replace('_', ' ', $displayStatus));
if ($booking['status'] === 'reschedule_requested') {
    $statusLabel = 'Reschedule Proposed';
}
$cancellationHold = (bool)$booking['cancellation_hold'];
if ((bool)$booking['release_unknown']) jsonResponse(['success'=>false,'state'=>'tracking_unavailable'], 503);
$arrivalStmt = $pdo->prepare('SELECT id,status FROM booking_arrival_requests WHERE booking_id=? ORDER BY id DESC LIMIT 1');
$arrivalStmt->execute([$bookingId]);
$arrivalRequest = $arrivalStmt->fetch();

$isLegacyModel = ($booking['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly';
$isSpecificModel = ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote';
$latestTravelAuth = $isSpecificModel ? SpecificQuoteTravelService::latestForBooking($pdo, (int)$booking['id']) : null;
$latestSettlement = $isSpecificModel ? SpecificQuoteSettlementService::latestForBooking($pdo, (int)$booking['id']) : null;
$paymentAcknowledgment = PaymentAcknowledgmentService::getForBooking($pdo, (int)$booking['id']);
$quoteOffered = false;
if ($isSpecificModel) {
    $offeredQuoteStmt = $pdo->prepare("SELECT EXISTS(SELECT 1 FROM booking_quotations WHERE booking_id=? AND status='offered')");
    $offeredQuoteStmt->execute([(int)$booking['id']]);
    $quoteOffered = (bool)$offeredQuoteStmt->fetchColumn();
}
$lifecycleState = [
    'status' => $booking['status'],
    'travel_auth_status' => $latestTravelAuth['status'] ?? null,
    'travel_started_at' => $booking['travel_started_at'],
    'started_at' => $booking['started_at'],
    'completed_at' => $booking['completed_at'],
    'customer_arrival_confirmed_at' => $latestTravelAuth['customer_arrival_confirmed_at'] ?? null,
    'worker_arrival_confirmed_at' => $latestTravelAuth['worker_arrival_confirmed_at'] ?? null,
    'worker_arrival_method' => $latestTravelAuth['worker_arrival_method'] ?? null,
    'arrival_method' => $isSpecificModel ? ($booking['arrival_method'] ?? null) : null,
    'arrived_at' => $isSpecificModel ? ($booking['arrival_verified_at'] ?? null) : null,
    'mutual_arrival_verified_at' => $latestTravelAuth['arrival_verified_at'] ?? null,
    'customer_safety_acknowledged_at' => $latestTravelAuth['customer_safety_acknowledged_at'] ?? null,
    'worker_safety_acknowledged_at' => $latestTravelAuth['worker_safety_acknowledged_at'] ?? null,
    'safety_verified_at' => $latestTravelAuth['safety_verified_at'] ?? null,
    'work_started_at' => $latestTravelAuth['work_started_at'] ?? null,
    'completion_status' => $latestTravelAuth['completion_status'] ?? 'none',
    'worker_completion_submitted_at' => $latestTravelAuth['worker_completion_submitted_at'] ?? null,
    'customer_completion_confirmed_at' => $latestTravelAuth['customer_completion_confirmed_at'] ?? null,
    'customer_completion_disputed_at' => $latestTravelAuth['customer_completion_disputed_at'] ?? null,
    'completion_verified_at' => $latestTravelAuth['completion_verified_at'] ?? null,
    'settlement_status' => $latestSettlement['status'] ?? null,
    'settlement_id' => $latestSettlement['id'] ?? null,
    'payment_ack_status' => $paymentAcknowledgment['status'] ?? null,
    'payment_ack_version' => $paymentAcknowledgment['version'] ?? null,
    'cancellation_hold' => $cancellationHold,
    'review_count' => (int)$booking['review_count'],
    'updated_at' => $booking['updated_at'],
];
$lifecycleFingerprint = bookingLifecycleFingerprint($lifecycleState);
$lifecycleRenderState = [
    'quote_offered' => $quoteOffered,
    'readiness_requested' => !empty($latestTravelAuth['readiness_requested_at']) && empty($latestTravelAuth['readiness_confirmed_at']),
    'safety_confirmed' => !empty($latestTravelAuth['safety_verified_at']),
    'viewer_safety_confirmed' => $role === ROLE_CUSTOMER
        ? !empty($latestTravelAuth['customer_safety_acknowledged_at'])
        : !empty($latestTravelAuth['worker_safety_acknowledged_at']),
    'completion_reported' => ($latestTravelAuth['completion_status'] ?? '') === 'submitted',
    'completion_disputed' => ($latestTravelAuth['completion_status'] ?? '') === 'disputed',
    'viewer_cash_confirmed' => $role === ROLE_WORKER
        ? in_array(($paymentAcknowledgment['status'] ?? ''), [PaymentAcknowledgmentService::STATUS_PENDING_CUSTOMER, PaymentAcknowledgmentService::STATUS_CONFIRMED], true)
        : ($paymentAcknowledgment['status'] ?? '') === PaymentAcknowledgmentService::STATUS_CONFIRMED,
    'both_cash_confirmed' => ($paymentAcknowledgment['status'] ?? '') === PaymentAcknowledgmentService::STATUS_CONFIRMED,
    'cash_disputed' => ($paymentAcknowledgment['status'] ?? '') === PaymentAcknowledgmentService::STATUS_DISPUTED,
    'review_url' => $role === ROLE_CUSTOMER
        ? BASE_URL . '/customer/reviews.php?booking_id=' . (int)$booking['id']
        : BASE_URL . '/worker/dashboard.php?booking_id=' . (int)$booking['id'],
];
$lifecycleHtml = renderBookingLifecycleStepper($booking, $role, $lifecycleRenderState);
$readinessExpired = $latestTravelAuth !== null && TravelDelayPolicy::readinessExpired($latestTravelAuth, time());
$originalArrival = $latestTravelAuth !== null ? TravelDelayPolicy::originalArrivalSeconds($latestTravelAuth) : null;
$specificTravelCanStart = $isSpecificModel
    && SpecificQuoteTravelService::enabled($pdo)
    && ActiveJobPolicy::travelEligibility($pdo, $booking)['can_start']
    && (bool)$currentUser['is_verified']
    && !empty($currentUser['email_verified_at'])
    && $latestTravelAuth !== null
    && ($latestTravelAuth['status'] ?? '') === 'confirmed'
    && !$readinessExpired;
$specificTrackingEligible = $isSpecificModel
    && SpecificQuoteTravelService::enabled($pdo)
    && !$cancellationHold
    && SpecificQuoteTravelService::isDeparted($booking)
    && (bool)$booking['customer_active'] && (bool)$booking['worker_active']
    && (bool)$booking['worker_verified'] && !empty($booking['email_verified_at'])
    && (int)$booking['other_active'] === 0;
echo json_encode([
    'success'               => true,
    'arrival_request_state' => $arrivalRequest ? $arrivalRequest['id'] . ':' . $arrivalRequest['status'] : '',
    'travel_can_start' => $role === ROLE_WORKER ? (($isLegacyModel && ActiveJobPolicy::travelEligibility($pdo, $booking)['can_start'] && (bool)$currentUser['is_verified'] && !empty($currentUser['email_verified_at'])) || $specificTravelCanStart) : null,
    'cancellation_hold' => $cancellationHold,
    'tracking_eligible' => ($isLegacyModel && !$cancellationHold && BookingCancellation::trackingEligible($booking)) || $specificTrackingEligible,
    'travel_auth_status' => $latestTravelAuth['status'] ?? null,
    'travel_auth_eta' => $latestTravelAuth ? (int)$latestTravelAuth['estimated_travel_minutes'] : null,
    'readiness_expired' => $readinessExpired,
    'original_expected_arrival_at' => $originalArrival === null ? null : date('Y-m-d H:i:s', $originalArrival),
    'reported_expected_arrival_at' => $latestTravelAuth['reported_expected_arrival_at'] ?? null,
    'delay_notified_at' => $latestTravelAuth['delay_notified_at'] ?? null,
    'delay_remedy_available' => $isSpecificModel && $specificTrackingEligible && $latestTravelAuth !== null
        && TravelDelayPolicy::remedyAvailable($latestTravelAuth, time()),
    'worker_arrival_confirmed_at' => $latestTravelAuth['worker_arrival_confirmed_at'] ?? null,
    'worker_arrival_method' => $latestTravelAuth['worker_arrival_method'] ?? null,
    'customer_arrival_confirmed_at' => $latestTravelAuth['customer_arrival_confirmed_at'] ?? null,
    'arrival_method' => $isSpecificModel ? ($booking['arrival_method'] ?? null) : null,
    'arrived_at' => $isSpecificModel ? ($booking['arrival_verified_at'] ?? null) : null,
    'mutual_arrival_verified_at' => $latestTravelAuth['arrival_verified_at'] ?? null,
    'customer_safety_acknowledged_at' => $latestTravelAuth['customer_safety_acknowledged_at'] ?? null,
    'worker_safety_acknowledged_at' => $latestTravelAuth['worker_safety_acknowledged_at'] ?? null,
    'safety_verified_at' => $latestTravelAuth['safety_verified_at'] ?? null,
    'work_started_at' => $latestTravelAuth['work_started_at'] ?? null,
    'completion_status' => $latestTravelAuth['completion_status'] ?? 'none',
    'worker_completion_submitted_at' => $latestTravelAuth['worker_completion_submitted_at'] ?? null,
    'customer_completion_confirmed_at' => $latestTravelAuth['customer_completion_confirmed_at'] ?? null,
    'customer_completion_disputed_at' => $latestTravelAuth['customer_completion_disputed_at'] ?? null,
    'completion_verified_at' => $latestTravelAuth['completion_verified_at'] ?? null,
    'settlement_status' => $latestSettlement['status'] ?? null,
    'payment_ack_status' => $paymentAcknowledgment['status'] ?? null,
    'lifecycle_fingerprint' => $lifecycleFingerprint,
    'lifecycle_html' => $lifecycleHtml,
    'tracking_release_ms' => (int)$booking['released_ms'],
    'travel_started_at_ms' => $booking['travel_started_at_ms'] === null ? null : (int)$booking['travel_started_at_ms'],
    'booking_id'            => (int)$booking['id'],
    'status'                => $booking['status'],
    'display_status'        => $displayStatus,
    'status_label'          => $statusLabel,
    'travel_started_at'     => $booking['travel_started_at'],
    'started_at'            => $booking['started_at'],
    'completed_at'          => $booking['completed_at'],
    'requires_admin_review' => (bool)$booking['requires_admin_review'],
    'updated_at'            => $booking['updated_at'],
]);
