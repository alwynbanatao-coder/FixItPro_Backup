<?php
/** Read-only dispatch snapshot; deadlines are ISO 8601 in Asia/Manila (+08:00). */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/worker_pending_requests.php';
require_once __DIR__ . '/../includes/booking_errors.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
requireLogin(ROLE_WORKER);
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    jsonResponse(['success'=>false, 'error'=>'Use GET to refresh requests.'], 405);
}
try {
    $pdo = getDB();
    $pendingBookings = getWorkerPendingRequests($pdo, (int)getCurrentUser()['id']);
    $scheduleDataById = fetchBookingSessionSchedules($pdo, array_column($pendingBookings, 'id'));
    $now = time();
    $requests = array_map(static fn(array $b): array => dispatchRequestData($b, $now, $scheduleDataById[(int)$b['id']] ?? []), $pendingBookings);
    jsonResponse([
        'success'=>true, 'has_pending'=>count($requests)>0,
        'booking'=>$requests[0] ?? null, 'requests'=>$requests,
        'requests_html'=>renderWorkerRequestList($pendingBookings, $scheduleDataById),
        'server_time'=>date(DATE_ATOM), 'server_time_ms'=>(int)floor(microtime(true)*1000),
        'timezone'=>'Asia/Manila',
    ]);
} catch (Throwable $exception) {
    bookingErrorResponse($exception, 'dispatch_read');
    jsonResponse(['success'=>false, 'error'=>'Could not load booking requests. Please retry.'], 500);
}