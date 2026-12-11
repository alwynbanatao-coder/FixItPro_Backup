<?php
/**
 * Worker Job Action API
 * POST /api/job_action.php
 *
 * Accepts or rejects incoming bookings for the authenticated worker.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingStateMachine.php';
require_once __DIR__ . '/../includes/booking_errors.php';

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed. Use POST.']);
    exit;
}

// Require worker session
requireLogin(ROLE_WORKER);

$currentUser = getCurrentUser();
$workerId = (int)$currentUser['id'];

// Check verification
if ((empty($currentUser['email_verified_at']) || !$currentUser['is_verified'])) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error'   => 'Your account must be email-verified and approved by admin before managing jobs.'
    ]);
    exit;
}

// Support JSON or Form POST
$rawInput = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true);

$action    = $_POST['action'] ?? ($jsonInput['action'] ?? '');
$rawBookingId = $_POST['booking_id'] ?? ($_POST['id'] ?? ($jsonInput['booking_id'] ?? ($jsonInput['id'] ?? null)));
$bookingId = is_string($rawBookingId) || is_int($rawBookingId)
    ? filter_var($rawBookingId, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]])
    : false;
$csrfToken = $_POST['csrf_token'] ?? ($jsonInput['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
$reason    = $_POST['reason'] ?? ($jsonInput['reason'] ?? '');

// CSRF validation
if (!isValidCsrfToken($csrfToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid or expired CSRF token. Please refresh.']);
    exit;
}

if ($bookingId === false) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Valid Booking ID is required.']);
    exit;
}
if (!is_string($reason)) {
    jsonResponse(['success'=>false, 'error'=>'The response reason must be text.'], 400);
}
$reason = trim($reason);

if (!in_array($action, ['accept', 'reject', 'decline'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid action. Allowed: accept, reject, decline.']);
    exit;
}

$pdo = getDB();

try {
    // Fetch booking
    $scopeSql = BookingPricing::serviceScopeSql('b', 'c');
    $stmt = $pdo->prepare("
        SELECT b.*, {$scopeSql} AS service_name, c.icon AS service_icon,
               u.name AS customer_name, u.phone AS customer_phone
        FROM bookings b
        LEFT JOIN categories c ON b.category_id = c.id
        JOIN users u ON b.customer_id = u.id
        WHERE b.id = ?
    ");
    $stmt->execute([$bookingId]);
    $booking = $stmt->fetch();

    if (!$booking) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Booking not found.']);
        exit;
    }

    if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Specific-service quotation bookings must be managed via quotation_requests.php.']);
        exit;
    }

    if (($booking['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly') {
        http_response_code(410);
        echo json_encode(['success' => false, 'error' => 'Legacy hourly booking acceptance and decline are retired. Historical records remain available for review.']);
        exit;
    }

    $stateMachine = new BookingStateMachine($pdo, $workerId, ROLE_WORKER);
    $transitionInput = $_POST + (is_array($jsonInput) ? $jsonInput : []);

    if ($action === 'accept') {
        $newStatus = $stateMachine->transition($bookingId, $action, $transitionInput);

        $dest = isset($booking['lat'], $booking['lng']) && $booking['lat'] !== null && $booking['lng'] !== null
            ? ((float)$booking['lat'] . ',' . (float)$booking['lng'])
            : ($booking['address'] . ', Bacolod City');
        $directionsUrl = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($dest);

        echo json_encode([
            'success'        => true,
            'action'         => 'accept',
            'status'         => $newStatus,
            'booking_id'     => $bookingId,
            'message'        => 'Job accepted successfully! Transitioning to active job view.',
            'directions_url' => $directionsUrl,
            'booking'        => [
                'id'             => (int)$booking['id'],
                'customer_name'  => $booking['customer_name'],
                'customer_phone' => $booking['customer_phone'] ?? '',
                'service_name'   => $booking['service_name'],
                'service_icon'   => $booking['service_icon'],
                'address'        => $booking['address'],
                'lat'            => $booking['lat'] !== null ? (float)$booking['lat'] : null,
                'lng'            => $booking['lng'] !== null ? (float)$booking['lng'] : null,
                'scheduled_at'   => $booking['scheduled_at'],
                'notes'          => $booking['notes'] ?? '',
                'total_price'    => $booking['total_price'] === null ? null : (float)$booking['total_price'],
                'estimated_labor_cost' => $booking['estimated_labor_cost'],
                'estimated_duration_hours' => $booking['estimated_duration_hours'],
                'status'         => $newStatus,
            ]
        ]);
        exit;
    } else {
        // reject or decline
        $declineReason = $reason !== '' ? $reason : 'Declined via worker dispatch reception';
        $transitionInput['reason'] = $declineReason;
        $newStatus = $stateMachine->transition($bookingId, $action, $transitionInput);

        echo json_encode([
            'success'        => true,
            'action'         => 'reject',
            'status'         => $newStatus,
            'booking_status' => $newStatus,
            'booking_id'     => $bookingId,
            'message'        => 'Job declined. Your remaining requests are still available.',
        ]);
        exit;
    }

} catch (Throwable $e) {
    if ($e instanceof BookingStateMachineException) {
        http_response_code($e->httpStatus);
        $message = $e->publicMessage === 'Not your booking.'
            ? 'Access denied: this booking is not assigned to you.'
            : $e->publicMessage;
        $response = ['success' => false, 'error' => $message];
        if ($e->currentStatus !== null) {
            $response['current_status'] = $e->currentStatus;
        }
        echo json_encode($response);
        exit;
    }

    $failure = bookingErrorResponse($e, 'dispatch_action');
    http_response_code($failure['expected'] ? 400 : 500);
    echo json_encode([
        'success' => false,
        'error'   => $failure['message']
    ]);
}
