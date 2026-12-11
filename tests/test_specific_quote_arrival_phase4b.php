<?php
declare(strict_types=1);
if (getenv('DB_NAME') !== 'skilledworker_backupdb_test' || getenv('DB_PORT') !== '3307') {
    throw new RuntimeException('Phase 4B tests require the isolated test database on port 3307.');
}
$argv[1] = 'library';
require __DIR__ . '/test_specific_quote_travel_phase4a.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

function p4bfixtureCommand(string $mode, ?array $data = null): string {
    $process = proc_open([PHP_BINARY, __DIR__ . '/test_specific_quote_travel_phase4a.php', $mode],
        [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Fixture process unavailable.');
    fwrite($pipes[0], $data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException($mode . ': ' . $err . $out);
    return $out;
}

function p4bdepart(PDO $p, array $fixture): array {
    $bid = (int)$fixture['bid']; $fx = $fixture['fx'];
    $service = new SpecificQuoteTravelService($p);
    p4alogin((int)$fx['worker'], 'worker');
    $auth = $service->requestReadiness($bid, 20, bin2hex(random_bytes(16)));
    p4alogin((int)$fx['customer'], 'customer');
    $service->confirmReadiness($bid, (int)$auth['id'], !empty($fixture['recipient']));
    p4alogin((int)$fx['worker'], 'worker');
    $service->depart($bid);
    return SpecificQuoteTravelService::latestForBooking($p, $bid);
}

function p4bfix(PDO $p, array $fixture, string $lat, string $lng, string $accuracy, int $fixMs): void {
    $p->prepare('INSERT INTO worker_locations(worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms,updated_at) VALUES (?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE booking_id=VALUES(booking_id),lat=VALUES(lat),lng=VALUES(lng),accuracy_m=VALUES(accuracy_m),fix_timestamp_ms=VALUES(fix_timestamp_ms),updated_at=NOW()')
        ->execute([(int)$fixture['fx']['worker'], (int)$fixture['bid'], $lat, $lng, $accuracy, $fixMs]);
}

$p = getDB();
$p->exec("SET time_zone='+08:00'");
if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Phase 4B connected database isolation failed.');
}
if (session_status() === PHP_SESSION_NONE) session_start();
$before = p4asnapshot($p);
$triggers = p4atriggers($p);
$priorRadius = getenv('FIXITPRO_SPECIFIC_ARRIVAL_RADIUS_METERS');
putenv('FIXITPRO_SPECIFIC_ARRIVAL_RADIUS_METERS=35');
p4acheck(ArrivalPolicy::specificQuoteRadiusMeters() === 35.0, 'Specific arrival radius accepts approved runtime configuration');
putenv($priorRadius === false ? 'FIXITPRO_SPECIFIC_ARRIVAL_RADIUS_METERS' : 'FIXITPRO_SPECIFIC_ARRIVAL_RADIUS_METERS=' . $priorRadius);

for ($scenario = 0; $scenario < 10; ++$scenario) {
    $fixture = json_decode(p4bfixtureCommand('browser_setup'), true, 512, JSON_THROW_ON_ERROR);
    try {
        $bid = (int)$fixture['bid']; $fx = $fixture['fx'];
        $service = new SpecificQuoteTravelService($p);
        if ($scenario === 1) {
            $p->prepare('UPDATE bookings SET recipient_name=?,recipient_phone=?,recipient_consent_at=NOW() WHERE id=?')
                ->execute(['Synthetic Adult Recipient', '09123456789', $bid]);
            $fixture['recipient'] = true;
        }
        $departed = p4bdepart($p, $fixture);
        p4acheck(!empty($departed['departed_at']) && $departed['status'] === 'departed', "Scenario {$scenario}: authorized departure exists before arrival");
        if ($scenario === 0) {
            $p->beginTransaction();
            try {
                p4areject(fn() => $p->prepare('UPDATE booking_travel_authorizations SET arrival_verified_at=NOW() WHERE id=?')->execute([(int)$departed['id']]), 'Database rejects mutual verification without either confirmation', 'ck_4b_mutual_arrival');
                p4areject(fn() => $p->prepare("UPDATE booking_travel_authorizations SET worker_arrival_method='gps' WHERE id=?")->execute([(int)$departed['id']]), 'Database rejects worker method without timestamp and GPS evidence', 'ck_4b_worker_arrival');
            } finally { $p->rollBack(); }
            $p->prepare('UPDATE bookings SET address=CONCAT(address, ?) WHERE id=?')->execute([' changed', $bid]);
            p4areject(fn() => $service->confirmWorkerArrival($bid, 'gps'), 'Changed agreement rejects arrival', 'agreement');
            $p->prepare('UPDATE bookings SET address=? WHERE id=?')->execute([$departed['address_snapshot'], $bid]);
            p4alogin((int)$fx['otherWorker'], 'worker');
            p4areject(fn() => $service->confirmWorkerArrival($bid, 'gps'), 'Foreign worker cannot confirm arrival', 'access denied');
            p4alogin((int)$fx['otherCustomer'], 'customer');
            p4areject(fn() => $service->confirmCustomerArrival($bid), 'Foreign customer cannot confirm arrival', 'access denied');
            p4alogin((int)$fx['worker'], 'worker');
            $now = (int)round(microtime(true) * 1000);
            p4bfix($p, $fixture, '10.67750000', '122.95090000', '10.00', $now);
            p4areject(fn() => $service->confirmWorkerArrival($bid, 'gps'), 'GPS outside 30-meter specific arrival radius rejected', 'closer');
            p4bfix($p, $fixture, '10.67650000', '122.95090000', '51.00', $now);
            p4areject(fn() => $service->confirmWorkerArrival($bid, 'gps'), 'Existing 50-meter accuracy rule rejects inaccurate fix', 'accuracy');
            p4bfix($p, $fixture, '10.67650000', '122.95090000', '10.00', (int)$departed['departed_at_ms'] - 1000);
            p4areject(fn() => $service->confirmWorkerArrival($bid, 'gps'), 'Worker-first confirmation rejects a pre-travel GPS fix', 'predates travel');
            p4bfix($p, $fixture, '10.67650000', '122.95090000', '10.00', $now - 61000);
            p4areject(fn() => $service->confirmWorkerArrival($bid, 'gps'), 'Existing 60-second rule rejects stale fix', 'stale');
            p4bfix($p, $fixture, '10.67650000', '122.95090000', '10.00', (int)round(microtime(true) * 1000));
            p4areject(fn() => $service->confirmWorkerArrival($bid, 'manual', 'I am at the agreed destination.', 'GPS unavailable.'), 'Manual fallback rejected while valid GPS is available', 'valid destination GPS');
            p4acheck($service->confirmWorkerArrival($bid, 'gps') === 'accepted', 'Worker GPS confirmation alone does not verify mutual arrival');
            p4acheck($service->confirmWorkerArrival($bid, 'gps') === 'accepted', 'Duplicate worker confirmation is idempotent');
            p4alogin((int)$fx['customer'], 'customer');
            p4acheck($service->confirmCustomerArrival($bid) === 'arrived', 'Customer independently completes GPS mutual arrival');
            p4acheck($service->confirmCustomerArrival($bid) === 'arrived', 'Duplicate customer confirmation is idempotent');
            $booking = $p->query("SELECT * FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
            $arrived = SpecificQuoteTravelService::latestForBooking($p, $bid);
            p4acheck($booking['status'] === 'arrived' && $booking['arrival_method'] === 'gps'
                && !empty($booking['travel_started_at']) && !empty($arrived['worker_arrival_confirmed_at'])
                && !empty($arrived['customer_arrival_confirmed_at']) && !empty($arrived['arrival_verified_at'])
                && $arrived['worker_fix_distance_m'] !== null, 'GPS arrival preserves departure and both audit confirmations');
            $q = $p->prepare("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=? AND to_status='arrived'");
            $q->execute([$bid]);
            p4acheck((int)$q->fetchColumn() === 1, 'Duplicate confirmations create one mutual arrival transition');
            p4areject(fn() => $service->chooseDelayRemedy($bid, 'cancel', 'Arrival already verified.'), 'Delay cancellation closes upon verified arrival', 'active departed');
            p4areject(fn() => (new BookingService($p, (int)$fx['worker'], 'worker'))->start($booking), 'Work start remains blocked before Phase 4C', 'legacy job execution');
            [$code, $statusOut] = p4asub('api/booking_status.php', (int)$fx['customer'], 'customer', 'GET', [], ['id' => (string)$bid]);
            $status = json_decode($statusOut, true);
            p4acheck($code === 0 && $status['tracking_eligible'] === false && $status['status'] === 'arrived'
                && $status['mutual_arrival_verified_at'] !== null && $status['arrival_method'] === 'gps'
                && !empty($status['arrived_at']) && array_key_exists('safety_verified_at', $status),
                'Status API returns GPS arrival and safety state after mutual arrival');
            [$workerPageCode, $workerPage] = p4asub('worker/dashboard.php', (int)$fx['worker'], 'worker', 'GET', [], ['booking_id' => (string)$bid]);
            p4acheck($workerPageCode === 0
                && str_contains($workerPage, 'Both parties verified arrival.')
                && str_contains($workerPage, "Your arrival and the customer's independent confirmation are recorded."),
                'Worker dashboard shows explicit feedback after customer completes mutual arrival');
            p4alogin((int)$fx['customer'], 'customer');
            $service->emergencyWithdraw($bid, 'Customer requires immediate safety withdrawal after arrival.');
            $afterSafety = SpecificQuoteTravelService::latestForBooking($p, $bid);
            $afterBooking = $p->query("SELECT status,travel_started_at FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
            p4acheck($afterBooking['status'] === 'cancelled' && $afterBooking['travel_started_at'] === $booking['travel_started_at']
                && $afterSafety['status'] === 'withdrawn' && $afterSafety['arrival_verified_at'] === $arrived['arrival_verified_at'], 'Post-arrival safety withdrawal preserves both arrival and departure evidence');
        } elseif ($scenario === 1) {
            $p->prepare('DELETE FROM worker_locations WHERE worker_id=?')->execute([(int)$fx['worker']]);
            p4alogin((int)$fx['customer'], 'customer');
            p4areject(fn() => $service->confirmCustomerArrival($bid), 'Third-party booking requires registered customer to check recipient', 'recipient');
            p4acheck($service->confirmCustomerArrival($bid, true) === 'accepted', 'Customer may independently confirm before worker after checking recipient');
            [$workerPageCode, $workerPage] = p4asub('worker/dashboard.php', (int)$fx['worker'], 'worker', 'GET', [], ['booking_id' => (string)$bid]);
            $noticeMatch = [];
            $noticeVisible = preg_match('/<div id="customerArrivalConfirmationNotice"([^>]*)>/', $workerPage, $noticeMatch) === 1
                && !str_contains($noticeMatch[1], 'hidden');
            p4acheck($workerPageCode === 0 && $noticeVisible
                && str_contains($workerPage, 'The customer has confirmed you are on-site.')
                && str_contains($workerPage, 'Confirm Arrival')
                && str_contains($workerPage, 'fresh GPS telemetry will attach automatically when available.'),
                'Worker dashboard offers direct confirmation after customer preconfirmation');
            p4alogin((int)$fx['worker'], 'worker');
            p4acheck($service->confirmWorkerArrival($bid, 'gps') === 'arrived', 'Customer-preconfirmed direct confirmation succeeds without GPS');
            $auth = SpecificQuoteTravelService::latestForBooking($p, $bid);
            $booking = $p->query("SELECT status,arrival_method,arrival_lat,arrival_lng,arrival_accuracy_m,arrival_distance_m,arrival_verified_at,travel_started_at FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
            p4acheck($booking['status'] === 'arrived' && $booking['arrival_method'] === 'manual' && $booking['arrival_lat'] === null
                && $booking['arrival_lng'] === null && $booking['arrival_accuracy_m'] === null && $booking['arrival_distance_m'] === null
                && !empty($booking['arrival_verified_at']) && !empty($booking['travel_started_at'])
                && str_contains($auth['worker_arrival_reason'], 'Customer-preconfirmed direct worker arrival')
                && str_contains($auth['worker_gps_failure'], 'unavailable'),
                'GPS-absent direct arrival records manual audit metadata without fabricated coordinates');
            [$statusCode, $statusOut] = p4asub('api/booking_status.php', (int)$fx['customer'], 'customer', 'GET', [], ['id' => (string)$bid]);
            $status = json_decode($statusOut, true);
            p4acheck($statusCode === 0 && $status['status'] === 'arrived' && $status['arrival_method'] === 'manual'
                && $status['arrived_at'] === $booking['arrival_verified_at']
                && !empty($status['customer_arrival_confirmed_at']) && !empty($status['worker_arrival_confirmed_at'])
                && array_key_exists('safety_verified_at', $status),
                'Status API exposes both confirmations, method, arrival time, and safety state');
        } elseif ($scenario === 2) {
            p4alogin((int)$fx['worker'], 'worker');
            p4bfix($p, $fixture, '10.67650000', '122.95090000', '10.00', (int)round(microtime(true) * 1000));
            $service->confirmWorkerArrival($bid, 'gps');
            [$a, $b] = p4aconcurrent('arrival_customer', (int)$fx['customer'], $bid, 0, null, 'emergency_worker', (int)$fx['worker']);
            $winner = ($a['code'] === 0 ? 1 : 0) + ($b['code'] === 0 ? 1 : 0);
            $booking = $p->query("SELECT status,travel_started_at FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
            $auth = SpecificQuoteTravelService::latestForBooking($p, $bid);
            p4acheck($winner >= 1 && in_array($booking['status'], ['arrived','cancelled'], true)
                && !empty($booking['travel_started_at'])
                && (($booking['status'] === 'arrived' && $auth['arrival_verified_at'] !== null && $auth['status'] === 'departed')
                    || ($booking['status'] === 'cancelled' && $auth['status'] === 'withdrawn')),
                'Arrival versus emergency withdrawal ends in a coherent arrived or cancelled state');
        } elseif ($scenario === 3) {
            p4alogin((int)$fx['worker'], 'worker');
            $service->emergencyWithdraw($bid, 'Worker requires immediate safety withdrawal before arrival.');
            p4areject(fn() => $service->confirmWorkerArrival($bid, 'manual', 'I reached the agreed destination.', 'GPS unavailable.'), 'Worker cannot confirm arrival after withdrawal', 'active departed');
            p4alogin((int)$fx['customer'], 'customer');
            p4areject(fn() => $service->confirmCustomerArrival($bid), 'Customer cannot confirm arrival after withdrawal', 'active departed');
            $auth = SpecificQuoteTravelService::latestForBooking($p, $bid);
            p4acheck($auth['status'] === 'withdrawn' && $auth['arrival_verified_at'] === null && !empty($auth['departed_at']), 'Withdrawal preserves departure evidence while closing arrival');
        } elseif ($scenario === 4 || $scenario === 5) {
            // Worker arrives (4=GPS, 5=manual) and is awaiting customer confirmation past the 30-min overdue threshold
            p4alogin((int)$fx['worker'], 'worker');
            if ($scenario === 4) {
                p4bfix($p, $fixture, '10.67650000', '122.95090000', '10.00', (int)round(microtime(true) * 1000));
                p4acheck($service->confirmWorkerArrival($bid, 'gps') === 'accepted', 'Scenario 4: GPS arrival awaiting customer confirmation');
            } else {
                p4acheck($service->confirmWorkerArrival($bid, 'manual', 'I am physically at the agreed destination.', 'GPS signal unavailable.') === 'accepted', 'Scenario 5: Manual arrival awaiting customer confirmation');
            }
            p4bfixtureCommand('browser_make_overdue', $fixture);
            $authOverdue = SpecificQuoteTravelService::latestForBooking($p, $bid);
            p4acheck(TravelDelayPolicy::remedyAvailable($authOverdue, time()) === false, "Scenario {$scenario}: TravelDelayPolicy::remedyAvailable() is false after worker arrival");
            p4areject(fn() => $service->reportEta($bid, 15), "Scenario {$scenario}: reportEta() rejected after worker arrival", 'arrival is recorded');
            p4alogin((int)$fx['customer'], 'customer');
            p4areject(fn() => $service->chooseDelayRemedy($bid, 'cancel', 'Attempted overdue cancel after worker arrived.'), "Scenario {$scenario}: chooseDelayRemedy(cancel) rejected after worker arrival", 'recorded arrival');
            p4areject(fn() => $service->chooseDelayRemedy($bid, 'request_reschedule', 'Attempted reschedule after worker arrived.'), "Scenario {$scenario}: chooseDelayRemedy(request_reschedule) rejected after worker arrival", 'recorded arrival');
            [$codeS, $stOut] = p4asub('api/booking_status.php', (int)$fx['customer'], 'customer', 'GET', [], ['id' => (string)$bid]);
            $stJson = json_decode($stOut, true);
            p4acheck($codeS === 0 && $stJson['delay_remedy_available'] === false && !empty($stJson['worker_arrival_confirmed_at']), "Scenario {$scenario}: booking_status.php hides delay_remedy_available after worker arrival");
            [$codeT, $trHtml] = p4asub('customer/tracking.php', (int)$fx['customer'], 'customer', 'GET', [], ['id' => (string)$bid]);
            p4acheck($codeT === 0 && !str_contains($trHtml, 'id="delayRemedyActions"') && str_contains($trHtml, 'Emergency / Safety Withdrawal') && str_contains($trHtml, 'Independently confirm physical arrival'), "Scenario {$scenario}: customer/tracking.php hides delay remedies while preserving emergency withdrawal and arrival confirmation");
            [$codeW, $wdHtml] = p4asub('worker/dashboard.php', (int)$fx['worker'], 'worker', 'GET', [], ['booking_id' => (string)$bid]);
            p4acheck($codeW === 0 && !str_contains($wdHtml, 'value="report_travel_eta"'), "Scenario {$scenario}: worker/dashboard.php hides report_travel_eta after worker arrival");
            p4acheck($service->confirmCustomerArrival($bid) === 'arrived', "Scenario {$scenario}: customer can still independently confirm arrival after overdue threshold");
        } elseif ($scenario === 6) {
            // Concurrent manual arrival vs overdue delay cancellation race
            p4bfixtureCommand('browser_make_overdue', $fixture);
            [$a, $b] = p4aconcurrent('arrival_worker_manual', (int)$fx['worker'], $bid, 0, null, 'delay_cancel', (int)$fx['customer']);
            $wins = ($a['code'] === 0 ? 1 : 0) + ($b['code'] === 0 ? 1 : 0);
            $booking = $p->query("SELECT status FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
            $authRace = SpecificQuoteTravelService::latestForBooking($p, $bid);
            p4acheck($wins === 1 && (
                ($booking['status'] === 'accepted' && !empty($authRace['worker_arrival_confirmed_at']) && $authRace['status'] === 'departed')
                || ($booking['status'] === 'cancelled' && $authRace['status'] === 'withdrawn' && $authRace['worker_arrival_confirmed_at'] === null)
            ), 'Scenario 6: Concurrent manual arrival vs delay cancellation has exactly 1 winner and coherent state');
        } elseif ($scenario === 7 || $scenario === 8) {
            p4alogin((int)$fx['customer'], 'customer');
            p4acheck($service->confirmCustomerArrival($bid) === 'accepted', "Scenario {$scenario}: customer preconfirms arrival");
            p4alogin((int)$fx['worker'], 'worker');
            $gpsTimestamp = $scenario === 7
                ? (int)$departed['departed_at_ms'] - 1000
                : (int)round(microtime(true) * 1000);
            $gpsLat = $scenario === 7 ? '10.67650000' : '10.67750000';
            p4bfix($p, $fixture, $gpsLat, '122.95090000', '10.00', $gpsTimestamp);
            p4acheck($service->confirmWorkerArrival($bid, 'gps') === 'arrived', "Scenario {$scenario}: invalid GPS does not block customer-preconfirmed direct arrival");
            $auth = SpecificQuoteTravelService::latestForBooking($p, $bid);
            $booking = $p->query("SELECT status,arrival_method,arrival_lat,arrival_lng,arrival_accuracy_m,arrival_distance_m FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
            p4acheck($booking['status'] === 'arrived' && $booking['arrival_method'] === 'manual'
                && $booking['arrival_lat'] === null && $booking['arrival_lng'] === null
                && $booking['arrival_accuracy_m'] === null && $booking['arrival_distance_m'] === null
                && str_contains($auth['worker_arrival_reason'], 'Customer-preconfirmed direct worker arrival')
                && !empty($auth['worker_gps_failure']),
                "Scenario {$scenario}: fallback records manual audit state without GPS coordinates");
        } else {
            p4alogin((int)$fx['customer'], 'customer');
            p4acheck($service->confirmCustomerArrival($bid) === 'accepted', 'Scenario 9: customer preconfirms arrival');
            p4alogin((int)$fx['worker'], 'worker');
            p4bfix($p, $fixture, '10.67650000', '122.95090000', '10.00', (int)round(microtime(true) * 1000));
            p4acheck($service->confirmWorkerArrival($bid, 'gps') === 'arrived', 'Scenario 9: customer-preconfirmed arrival records valid GPS telemetry');
            $auth = SpecificQuoteTravelService::latestForBooking($p, $bid);
            $booking = $p->query("SELECT status,arrival_method,arrival_lat,arrival_lng,arrival_accuracy_m,arrival_distance_m FROM bookings WHERE id={$bid}")->fetch(PDO::FETCH_ASSOC);
            p4acheck($booking['status'] === 'arrived' && $booking['arrival_method'] === 'gps'
                && $booking['arrival_lat'] !== null && $booking['arrival_lng'] !== null
                && $booking['arrival_accuracy_m'] !== null && $booking['arrival_distance_m'] !== null
                && $auth['worker_arrival_method'] === 'gps' && $auth['worker_fix_lat'] !== null,
                'Scenario 9: customer-preconfirmed arrival stores fresh GPS evidence');
        }
    } finally {
        p4bfixtureCommand('browser_cleanup', $fixture);
    }
}
p4acheck($before === p4asnapshot($p) && $triggers === p4atriggers($p), 'Phase 4B fixtures restore exact test rows and trigger fingerprints');
echo "ALL PHASE 4B ARRIVAL CHECKS PASSED\n";
