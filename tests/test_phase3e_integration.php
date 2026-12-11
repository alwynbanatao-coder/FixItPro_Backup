<?php
declare(strict_types=1);

putenv('FIXITPRO_PHASE3B_TEST=1');
$_ENV['FIXITPRO_PHASE3B_TEST'] = '1';

require_once __DIR__ . '/test_guard.php';
session_set_save_handler(fn() => true, fn() => true, fn() => '', fn() => true, fn() => true, fn() => 0);
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT'] = static function () {
    throw new RuntimeException('Unexpected email');
};
require_once __DIR__ . '/../includes/classes/QuotationRequestService.php';
require_once __DIR__ . '/../includes/customer_profile.php';

function e3check(bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException('ASSERTION FAILED: ' . $msg);
    }
    echo "[PASS] {$msg}\n";
}

function e3labor(string $amount): array {
    return ['method' => 'fixed', 'amount' => $amount, 'scope_note' => 'Complete agreed tasks and verify the finished service'];
}

function e3reject(callable $fn, string $msg, ?string $expectedSubstr = null): void {
    try {
        $fn();
    } catch (Throwable $e) {
        if ($expectedSubstr !== null && stripos($e->getMessage(), $expectedSubstr) === false) {
            throw new RuntimeException("ASSERTION FAILED ({$msg}): expected '{$expectedSubstr}', got: " . $e->getMessage());
        }
        echo "[PASS] {$msg}\n";
        return;
    }
    throw new RuntimeException('ASSERTION FAILED (expected rejection): ' . $msg);
}

function e3login(int $uid, string $role): void {
    $_SESSION['user_id'] = $uid;
    $_SESSION['user_role'] = $role;
    $_SESSION['role'] = $role;
    $_SESSION['user_name'] = 'Phase3E ' . $role;
    $_SESSION['csrf_token'] = str_repeat('e', 64);
}

function e3snapshot(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $rows = $pdo->query("SELECT * FROM `{$t}`")->fetchAll(PDO::FETCH_ASSOC);
        $hashes = array_map(fn($r) => hash('sha256', serialize($r)), $rows);
        sort($hashes);
        $out[$t] = ['count' => count($hashes), 'hash' => hash('sha256', serialize($hashes))];
    }
    return $out;
}

function e3fixture(PDO $p): array {
    $users = [];
    foreach (['customer', 'worker', 'customer', 'admin'] as $role) {
        $p->prepare('INSERT INTO users(name,email,password,role,phone,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,?,1,1,NOW())')
            ->execute(['Synthetic Phase3E', bin2hex(random_bytes(10)) . '@example.test', 'disabled', $role, '09123456789']);
        $users[] = (int)$p->lastInsertId();
    }
    [$customer, $worker, $otherCustomer, $admin] = $users;
    $p->prepare("UPDATE users SET address='Synthetic Lacson Street',default_barangay='Barangay 1',default_landmark='Near synthetic landmark',default_lat=10.6765,default_lng=122.9509 WHERE id IN (?,?)")->execute([$customer, $otherCustomer]);
    saveCustomerDeclarations($p, $customer, ['adult_declared' => true, 'terms_accepted' => true, 'safety_accepted' => true]);
    saveCustomerDeclarations($p, $otherCustomer, ['adult_declared' => true, 'terms_accepted' => true, 'safety_accepted' => true]);

    $p->prepare("INSERT INTO worker_profiles(user_id,service_lat,service_lng,is_available,accepts_advance_booking,bio,hourly_rate,resume_completed_at,safety_pledge_agreed_at) VALUES (?,10.6765,122.9509,0,1,'Synthetic phase3e worker bio.',450.00,NOW(),NOW())")
        ->execute([$worker]);
    $profile = (int)$p->lastInsertId();
    for ($day = 0; $day < 7; $day++) {
        $p->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00','18:00:00')")
            ->execute([$profile, $day]);
    }
    $catId = (int)$p->query("SELECT id FROM categories WHERE name = 'House Cleaning' LIMIT 1")->fetchColumn();
    $p->prepare("INSERT INTO worker_services(worker_id,category_id,status,declared_skills,declared_tools,safety_pledged_at,hourly_rate) VALUES (?,?,'eligible','General repair','Hand tools',NOW(),450.00)")->execute([$profile, $catId]);

    $serviceRows = $p->query("SELECT id,qualification_class,reference_price_lower,reference_price_unit FROM service_catalog WHERE qualification_class = 'practical_experience' AND reference_price_unit = 'Job' AND is_active = 1 AND available_for_new_bookings = 1 ORDER BY reference_price_lower ASC,id ASC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
    $services = array_map('intval', array_column($serviceRows, 'id'));
    if (count($services) !== 3) throw new RuntimeException('Three active, bookable practical-experience services are required by the Phase 3E fixture.');
    $ineligibleSvc = (int)$p->query("SELECT id FROM service_catalog WHERE qualification_class = 'practical_experience' AND reference_price_unit = 'Job' AND is_active = 1 AND available_for_new_bookings = 1 AND id NOT IN (" . implode(',', $services) . ") ORDER BY id ASC LIMIT 1")->fetchColumn();
    if ($ineligibleSvc < 1) throw new RuntimeException('A fourth active, bookable practical-experience service is required for the worker-ineligibility revision check.');
    foreach ($serviceRows as $service) {
        $sid = (int)$service['id'];
        $class = (string)$service['qualification_class'];
        $p->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date) VALUES (?,'Synthetic Phase3E evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")
            ->execute([$profile, $admin]);
        $cid = (int)$p->lastInsertId();
        $p->prepare("INSERT INTO worker_specific_services(worker_id,service_id,starting_price,starting_price_unit,approval_status,evidence_summary,reviewed_by,reviewed_at,is_active) VALUES (?,?,?,?,'approved','Synthetic review',?,NOW(),1)")
            ->execute([$profile, $sid, $service['reference_price_lower'], $service['reference_price_unit'], $admin]);
        $cert = $p->query('SELECT * FROM worker_certifications WHERE id=' . $cid)->fetch();
        $p->prepare("INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes,credential_fingerprint) VALUES (?,?,?,?,'verified',?,NOW(),'Synthetic relevance',?)")
            ->execute([$profile, $sid, $cid, $class, $admin, WorkerSpecificServiceManagement::fingerprint($cert)]);
    }

    return compact('customer', 'worker', 'otherCustomer', 'admin', 'profile', 'services', 'ineligibleSvc', 'catId');
}

function e3triggers(PDO $pdo): array {
    $q = $pdo->query("SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_TIMING, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME");
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function e3sub(string $target, int $uid, string $role, string $method = 'GET', array $post = [], array $get = [], bool $phase3bEnabled = true): array {
    $cmd = [PHP_BINARY, __FILE__, 'handler', $target, (string)$uid, $role, $method, json_encode($post), json_encode($get), $phase3bEnabled ? '1' : '0'];
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($p);
    return [$code, $out];
}

function e3concurrent(array $job1, array $job2, bool $phase3bEnabled = true): array {
    $barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p3e_barrier_' . bin2hex(random_bytes(4));
    $flag = $phase3bEnabled ? '1' : '0';
    $p1 = proc_open(array_merge([PHP_BINARY, __FILE__, 'concurrent'], $job1, [$barrier, '1', $flag]), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
    $p2 = proc_open(array_merge([PHP_BINARY, __FILE__, 'concurrent'], $job2, [$barrier, '2', $flag]), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
    fclose($pipes1[0]); fclose($pipes2[0]);
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        if (file_exists($barrier . '.1') && file_exists($barrier . '.2')) break;
        usleep(10000);
    }
    file_put_contents($barrier . '.go', '1');
    $out1 = stream_get_contents($pipes1[1]) . stream_get_contents($pipes1[2]);
    $out2 = stream_get_contents($pipes2[1]) . stream_get_contents($pipes2[2]);
    fclose($pipes1[1]); fclose($pipes1[2]); fclose($pipes2[1]); fclose($pipes2[2]);
    $c1 = proc_close($p1); $c2 = proc_close($p2);
    @unlink($barrier . '.1'); @unlink($barrier . '.2'); @unlink($barrier . '.go');
    return [['code' => $c1, 'out' => trim($out1)], ['code' => $c2, 'out' => trim($out2)]];
}

if (($argv[1] ?? '') === 'handler') {
    $target = (string)$argv[2];
    $uid = (int)$argv[3];
    $role = (string)$argv[4];
    $method = (string)$argv[5];
    $post = json_decode((string)$argv[6], true) ?: [];
    $get = json_decode((string)($argv[7] ?? '[]'), true) ?: [];
    $flag = ($argv[8] ?? '1') === '1' ? '1' : '0';
    putenv('FIXITPRO_PHASE3B_TEST=' . $flag);
    $_ENV['FIXITPRO_PHASE3B_TEST'] = $flag;
    if (session_status() === PHP_SESSION_NONE) session_start();
    if ($uid > 0 && $role !== 'guest') {
        e3login($uid, $role);
    } else {
        $_SESSION = [];
    }
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = '/' . $target . ($get ? '?' . http_build_query($get) : '');
    $_SERVER['SCRIPT_NAME'] = '/' . $target;
    $_GET = $get;
    $_POST = ($method === 'POST' && isset($_SESSION['csrf_token'])) ? array_merge($post, ['csrf_token' => $_SESSION['csrf_token']]) : $post;
    chdir(dirname(__DIR__));
    if (in_array($target, ['api/booking.php', 'api/job_action.php', 'quotation_requests.php', 'api/complaints.php', 'customer/discover.php', 'customer/book.php'], true)) {
        register_shutdown_function(static function () use ($target): void {
            echo "\nHTTP_CODE:" . http_response_code() . "\nHEADERS:" . implode('|', headers_list()) . "\nFLASH:" . ($_SESSION['flash']['error'] ?? '');
            if ($target === 'customer/discover.php' && isset($_SESSION['redirect_after_login'])) {
                echo "\nINTENT_TARGET:" . $_SESSION['redirect_after_login'];
            }
        });
    }
    require dirname(__DIR__) . '/' . $target;
    exit(0);
}

if (($argv[1] ?? '') === 'concurrent') {
    $mode = (string)$argv[2];
    $uid = (int)$argv[3];
    $bid = (int)$argv[4];
    $qid = (int)$argv[5];
    $barrier = (string)$argv[6];
    $slot = (string)$argv[7];
    $flag = ($argv[8] ?? '1') === '1' ? '1' : '0';
    putenv('FIXITPRO_MULTIPLE_BOOKING_OFFERS=0');
    putenv('FIXITPRO_PHASE3B_TEST=' . $flag);
    $_ENV['FIXITPRO_PHASE3B_TEST'] = $flag;
    if (session_status() === PHP_SESSION_NONE) session_start();
    $pdo = getDB();
    $pdo->exec("SET time_zone='+08:00'");
    file_put_contents($barrier . '.' . $slot, 'ready');
    $deadline = microtime(true) + 5.0;
    while (!file_exists($barrier . '.go') && microtime(true) < $deadline) usleep(5000);
    try {
        if ($mode === 'legacy_accept') {
            e3login($uid, 'worker');
            $row = $pdo->query("SELECT * FROM bookings WHERE id = {$bid}")->fetch(PDO::FETCH_ASSOC);
            (new BookingService($pdo, $uid, 'worker'))->accept($row);
        } elseif ($mode === 'legacy_create') {
            e3login($uid, 'customer');
            $catId = $bid;
            $workerUid = $qid;
            $date = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+11 days')->format('Y-m-d');
            (new BookingService($pdo, $uid, 'customer'))->createBooking(
                $uid,
                $workerUid,
                $catId,
                $date . ' 10:00:00',
                'Phase 3E disabled flag race test booking',
                'Synthetic Lacson Street, Near synthetic landmark, Barangay 1, Bacolod City',
                10.6765,
                122.9509,
                null,
                false,
                2,
                true
            );
        } else {
            e3login($uid, 'customer');
            (new QuotationRequestService($pdo))->accept($bid, $qid);
        }
        echo "OK\n";
        exit(0);
    } catch (Throwable $e) {
        echo "ERR: " . $e->getMessage() . "\n";
        exit(2);
    }
}

$pdo = getDB();
$pdo->exec("SET time_zone='+08:00'");
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if ($dbName !== 'skilledworker_backupdb_test' || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Isolation check failed');
}
e3check(true, "Connected to isolated test database ({$dbName})");

$devPdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=skilledworker_backupdb;charset=utf8mb4', DB_USER, DB_PASS);
$devBefore = e3snapshot($devPdo);
$testBefore = e3snapshot($pdo);
$triggersBefore = e3triggers($pdo);

// 1. Cutover & environment isolation verification
$expectedDevCutover = defined('SPECIFIC_QUOTE_CUTOVER_ENABLED') && SPECIFIC_QUOTE_CUTOVER_ENABLED === true;
e3check(BookingPricing::specificQuoteEnabled($devPdo) === $expectedDevCutover && QuotationRequestService::enabled($devPdo) === $expectedDevCutover, $expectedDevCutover ? 'Authorized local cutover enabled on skilledworker_backupdb:3307 without mutating data' : 'Phase 3E rollout remains disabled in development skilledworker_backupdb even with test flag');
e3check(BookingPricing::specificQuoteEnabled($pdo) === true, 'Phase 3E rollout enabled in isolated skilledworker_backupdb_test');

if (session_status() === PHP_SESSION_NONE) session_start();
$svc = new QuotationRequestService($pdo);

try {
    // 2. Transactional cutover, lifecycle, and model-aware visibility checks
    $pdo->beginTransaction();
    $fx = e3fixture($pdo);

    // 2a. Legacy BookingService::createBooking() blocked when cutover enabled
    e3login($fx['customer'], 'customer');
    $bsvcCust = new BookingService($pdo, $fx['customer'], 'customer');
    $date5 = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+5 days')->format('Y-m-d');
    e3reject(fn() => $bsvcCust->createBooking(
        $fx['customer'],
        $fx['worker'],
        $fx['catId'],
        $date5 . ' 10:00:00',
        'Attempted legacy booking bypass',
        '123 Lacson St, Bacolod City',
        10.6765,
        122.9509
    ), 'Direct BookingService::createBooking() remains retired regardless of feature flags', 'retired');

    // 2b. Complete specific-quote flow + staged 3rd service excluded from model-aware visibility
    $at5 = $date5 . ' 10:00:00';
    $bid = $svc->create([
        'services' => implode(',', [$fx['services'][0], $fx['services'][1]]),
        'worker_id' => (string)$fx['worker'],
        'preferred_at' => $at5,
        'description' => 'Phase 3E model aware visibility test',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
    e3login($fx['worker'], 'worker');
    $qid1 = $svc->offer($bid, [
        'proposed_at' => $at5,
        'duration_minutes' => '90',
        'labor' => [$fx['services'][0] => e3labor('350.00'), $fx['services'][1] => e3labor('500.00')],
        'materials' => [['service_id' => (string)$fx['services'][0], 'description' => 'Sealant', 'quantity' => '1', 'unit' => 'Tube', 'unit_amount' => '150.00', 'supplied_by' => 'worker']],
    ]);
    e3login($fx['customer'], 'customer');
    $svc->accept($bid, $qid1);

    // Stage an unapproved 3rd service in a pending revision
    e3login($fx['worker'], 'worker');
    $qidRev = $svc->reviseOffer($bid, [
        'revision_note' => 'Pending 3rd service',
        'services' => implode(',', $fx['services']),
        'proposed_at' => $at5,
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => e3labor('500.00'), $fx['services'][1] => e3labor('500.00'), $fx['services'][2] => e3labor('500.00')],
    ]);

    // Insert a historical legacy_hourly booking for the same customer/worker on another day to test mixed visibility
    $date6 = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+6 days')->format('Y-m-d');
    $pdo->prepare("INSERT INTO bookings (customer_id, worker_id, category_id, booking_model, status, scheduled_at, estimated_duration_hours, hourly_rate_snapshot, estimated_labor_cost, address, lat, lng) VALUES (?, ?, ?, 'legacy_hourly', 'accepted', ?, 2, 450.00, 900.00, '123 Lacson St', 10.6765, 122.9509)")
        ->execute([$fx['customer'], $fx['worker'], $fx['catId'], $date6 . ' 10:00:00']);
    $legacyHistBid = (int)$pdo->lastInsertId();

    $scopeSql = BookingPricing::serviceScopeSql('b', 'c');
    $totalSql = BookingPricing::displayTotalSql('b');
    $visStmt = $pdo->prepare("SELECT b.id, b.booking_model, {$scopeSql} AS scope_name, {$totalSql} AS display_total FROM bookings b LEFT JOIN categories c ON b.category_id = c.id WHERE b.id IN (?, ?) ORDER BY b.id ASC");
    $visStmt->execute([$bid, $legacyHistBid]);
    $visRows = $visStmt->fetchAll(PDO::FETCH_ASSOC);
    $stagedSvcName = (string)$pdo->query('SELECT name FROM service_catalog WHERE id = ' . $fx['services'][2])->fetchColumn();
    e3check(count($visRows) === 2, 'Model-aware LEFT JOIN query returns both specific_quote and legacy_hourly bookings without duplicates');
    e3check((string)$visRows[0]['display_total'] === '1000.00' && !str_contains($visRows[0]['scope_name'], $stagedSvcName), 'Specific-quote booking displays accepted PHP 1000.00 total and excludes unapproved staged service');
    e3check((string)$visRows[1]['display_total'] === '900.00' && $visRows[1]['scope_name'] === 'House Cleaning', 'Historical legacy booking preserves category name and hourly total');

    // 2c. Incompatible legacy lifecycle actions rejected; shared rescheduling remains specific_quote-compatible
    $bRow = $pdo->query("SELECT * FROM bookings WHERE id = {$bid}")->fetch(PDO::FETCH_ASSOC);
    $bsvcWorker = new BookingService($pdo, $fx['worker'], 'worker');
    e3reject(fn() => $bsvcWorker->accept($bRow), 'Legacy BookingService::accept() rejects specific_quote booking');
    e3reject(fn() => $bsvcWorker->decline($bRow, 'Legacy decline'), 'Legacy BookingService::decline() rejects specific_quote booking');
    $bsvcWorker->reschedule($bRow, $date6 . ' 13:00:00');
    $specificReschedule = $pdo->query("SELECT * FROM bookings WHERE id = {$bid}")->fetch(PDO::FETCH_ASSOC);
    $customerRescheduleService = new BookingService($pdo, $fx['customer'], 'customer');
    e3check($specificReschedule['status'] === 'reschedule_requested'
        && $customerRescheduleService->acceptReschedule($specificReschedule) === 'accepted',
        'Specific_quote rescheduling and counterparty acceptance remain functional');
    e3reject(fn() => $bsvcWorker->startTravel($bid), 'Legacy BookingService::startTravel() rejects specific_quote booking');
    e3reject(fn() => $bsvcWorker->arrived($bRow), 'Legacy BookingService::arrived() rejects specific_quote booking');
    e3reject(fn() => $bsvcWorker->start($bRow), 'Legacy BookingService::start() rejects specific_quote booking');
    e3reject(fn() => $bsvcWorker->complete($bRow), 'Legacy BookingService::complete() rejects specific_quote booking');

    // 2d. Exact 30/60/90-minute appointment boundary checks (15:00 standard slot)
    $dateDur = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+8 days')->format('Y-m-d');
    $at1500 = $dateDur . ' 15:00:00';
    $durWeekday = (int)date('w', strtotime($at1500));
    e3login($fx['customer'], 'customer');
    $bidDur = $svc->create([
        'services' => (string)$fx['services'][0],
        'worker_id' => (string)$fx['worker'],
        'preferred_at' => $at1500,
        'description' => 'Phase 3E exact duration boundary test request',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
    $pdo->prepare("UPDATE worker_schedule SET end_time = '15:30:00' WHERE worker_id = ? AND weekday = ?")->execute([$fx['profile'], $durWeekday]);
    e3login($fx['worker'], 'worker');
    $q30 = $svc->offer($bidDur, ['proposed_at' => $at1500, 'duration_minutes' => '30', 'labor' => [$fx['services'][0] => e3labor('300.00')]]);
    e3check($q30 > 0, '30-minute offer succeeds inside 15:00-15:30 shift without 1-hour ceil rounding rejection');
    $svc->respond($bidDur, $q30, 'withdraw', 'Testing 60-minute boundary');
    e3reject(fn() => $svc->offer($bidDur, ['proposed_at' => $at1500, 'duration_minutes' => '60', 'labor' => [$fx['services'][0] => e3labor('300.00')]]), '60-minute offer rejects when shift ends at 15:30:00', 'working hours');
    $pdo->prepare("UPDATE worker_schedule SET end_time = '16:00:00' WHERE worker_id = ? AND weekday = ?")->execute([$fx['profile'], $durWeekday]);
    $q60 = $svc->offer($bidDur, ['proposed_at' => $at1500, 'duration_minutes' => '60', 'labor' => [$fx['services'][0] => e3labor('300.00')]]);
    e3check($q60 > 0, '60-minute offer succeeds inside 15:00-16:00 shift');
    $svc->respond($bidDur, $q60, 'withdraw', 'Testing 90-minute boundary');
    e3reject(fn() => $svc->offer($bidDur, ['proposed_at' => $at1500, 'duration_minutes' => '90', 'labor' => [$fx['services'][0] => e3labor('300.00')]]), '90-minute offer rejects when shift ends at 16:00:00', 'working hours');
    $pdo->prepare("UPDATE worker_schedule SET end_time = '18:00:00' WHERE worker_id = ? AND weekday = ?")->execute([$fx['profile'], $durWeekday]);

    // 2e. Maintenance watchdog skips pre-Phase-4 accepted specific_quote bookings while still flagging legacy
    require_once __DIR__ . '/../includes/booking_maintenance.php';
    $pdo->prepare("UPDATE bookings SET scheduled_at = DATE_SUB(NOW(), INTERVAL 3 HOUR) WHERE id = ?")->execute([$bid]);
    $pdo->prepare("INSERT INTO bookings (customer_id, worker_id, category_id, booking_model, status, scheduled_at, estimated_duration_hours, hourly_rate_snapshot, estimated_labor_cost, address, lat, lng) VALUES (?, ?, ?, 'legacy_hourly', 'accepted', DATE_SUB(NOW(), INTERVAL 3 HOUR), 2, 450.00, 900.00, '123 Lacson St', 10.6765, 122.9509)")
        ->execute([$fx['customer'], $fx['worker'], $fx['catId']]);
    $legacyWatchdogBid = (int)$pdo->lastInsertId();
    $attentionIds = array_map(static fn(array $r): int => (int)$r['id'], findBookingsNeedingAttention($pdo));
    e3check(!in_array($bid, $attentionIds, true) && in_array($legacyWatchdogBid, $attentionIds, true), 'findBookingsNeedingAttention() excludes accepted specific_quote and flags overdue legacy booking');

    // 2f. Admin dashboard popularServices renders completed specific-quote service names (no lump bucket)
    $pdo->prepare("UPDATE bookings SET status = 'completed' WHERE id = ?")->execute([$bid]);
    $popRows = $pdo->query("
        SELECT svc.name, MAX(svc.icon) AS icon, COUNT(*) AS cnt
        FROM (
            SELECT c.name, c.icon FROM bookings b JOIN categories c ON b.category_id = c.id WHERE b.status = 'completed' AND b.booking_model = 'legacy_hourly'
            UNION ALL
            SELECT bqs.service_name_snapshot AS name, sc_cat.icon AS icon FROM bookings b JOIN booking_quotation_services bqs ON bqs.quotation_id = b.accepted_quotation_id LEFT JOIN service_catalog sc ON sc.id = bqs.service_id LEFT JOIN categories sc_cat ON sc_cat.id = sc.category_id WHERE b.status = 'completed' AND b.booking_model = 'specific_quote'
        ) svc GROUP BY svc.name
    ")->fetchAll(PDO::FETCH_ASSOC);
    $popNames = array_column($popRows, 'name');
    $qSvc1Name = (string)$pdo->query('SELECT name FROM service_catalog WHERE id = ' . $fx['services'][0])->fetchColumn();
    e3check(in_array($qSvc1Name, $popNames, true) && !in_array('Specific-Service Request', $popNames, true), 'Completed specific_quote catalog services aggregate accurately in popular services without catch-all label');

    // 2g. Multi-service booking intent persistence helpers
    require_once __DIR__ . '/../includes/booking_intent.php';
    $sess = [];
    $intent = rememberBookingIntent($sess, ['services' => $fx['services'][1] . ',' . $fx['services'][0] . ',' . $fx['services'][0], 'worker_id' => (string)$fx['worker']]);
    e3check($intent['services'] === [$fx['services'][0], $fx['services'][1]] && str_contains(bookingIntentTarget($intent, '/Skilledworkers2-backup-20261122', true), 'services=' . $fx['services'][0] . '%2C' . $fx['services'][1]), 'Multi-service and worker booking intent deduplicates, sorts, and builds discover target');
    e3check(safeAuthRedirect('/quotation_requests.php?id=' . $bid, 'customer') !== null && safeAuthRedirect('//evil.example/quotation_requests.php', 'customer') === null, 'safeAuthRedirect allows quotation_requests.php safely and blocks external host');

    $pdo->rollBack();

    // 3. Committed-fixture HTTP + Mixed-Model Concurrency with multipleOffers disabled
    $pdo->beginTransaction();
    $fx = e3fixture($pdo);
    $dateMix = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+7 days')->format('Y-m-d');
    $pdo->prepare("INSERT INTO bookings (customer_id, worker_id, category_id, booking_model, status, scheduled_at, estimated_duration_hours, hourly_rate_snapshot, estimated_labor_cost, address, lat, lng) VALUES (?, ?, ?, 'legacy_hourly', 'pending', ?, 2, 450.00, 900.00, '123 Lacson St', 10.6765, 122.9509)")
        ->execute([$fx['otherCustomer'], $fx['worker'], $fx['catId'], $dateMix . ' 14:00:00']);
    $bidMixLeg = (int)$pdo->lastInsertId();

    e3login($fx['customer'], 'customer');
    $bidMixQuote = $svc->create([
        'services' => implode(',', [$fx['services'][0], $fx['services'][1]]),
        'worker_id' => (string)$fx['worker'],
        'preferred_at' => $dateMix . ' 10:00:00',
        'description' => 'Phase 3E mixed concurrency quotation request',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
    e3login($fx['worker'], 'worker');
    $qidMixQuote = $svc->offer($bidMixQuote, [
        'proposed_at' => $dateMix . ' 10:00:00',
        'duration_minutes' => '90',
        'labor' => [$fx['services'][0] => e3labor('500.00'), $fx['services'][1] => e3labor('500.00')],
    ]);
    $createdBids = [$bidMixLeg, $bidMixQuote];
    $pdo->commit();

    try {
        // 3a. Unified navigation, service preservation, and cutover HTTP checks
        putenv('FIXITPRO_MULTIPLE_BOOKING_OFFERS=0');
        e3check(AppointmentValidator::schedulingGuardEnabled($pdo) === true, 'Centralized schedulingGuardEnabled() stays active when specific_quote is enabled even with multipleOffers=0');

        [$c, $dashHtml] = e3sub('customer/dashboard.php', $fx['customer'], 'customer', 'GET');
        e3check($c === 0 && str_contains($dashHtml, '/customer/discover.php') && !str_contains($dashHtml, '/customer/book.php') && !str_contains($dashHtml, 'minimum labor'), 'Customer dashboard shows unified Book a Service -> discover.php without duplicate book.php or hourly pricing labels');

        [$c, $discHtml] = e3sub('customer/discover.php', $fx['customer'], 'customer', 'GET', [], ['services' => $fx['services'][0] . ',' . $fx['services'][1], 'worker_id' => (string)$fx['worker']]);
        e3check($c === 0 && str_contains($discHtml, 'My quotation requests') && !str_contains($discHtml, 'awaiting the next rollout') && str_contains($discHtml, '"auto_search":true') && str_contains($discHtml, 'Pre-selected worker:'), 'Customer discover page preserves pre-selected services and worker under enabled rollout');

        [$c, $wpHtml] = e3sub('customer/worker_profile.php', $fx['customer'], 'customer', 'GET', [], ['id' => (string)$fx['worker']]);
        e3check($c === 0 && str_contains($wpHtml, '/customer/discover.php?worker_id=' . $fx['worker']) && !str_contains($wpHtml, '/customer/book.php') && !str_contains($wpHtml, 'discover.php&') && !str_contains($wpHtml, 'Hourly rates from'), 'Worker profile routes to discover.php with valid query string and removes hourly pricing labels');

        [$c, $qrNewHtml] = e3sub('quotation_requests.php', $fx['customer'], 'customer', 'GET', [], ['new' => '1', 'services' => $fx['services'][0] . ',' . $fx['services'][1], 'worker_id' => (string)$fx['worker']]);
        e3check($c === 0 && str_contains($qrNewHtml, 'services=' . $fx['services'][0] . '%2C' . $fx['services'][1]) && str_contains($qrNewHtml, 'value="' . $fx['services'][0] . ',' . $fx['services'][1] . '"'), 'quotation_requests.php preserves selected services into form and discovery back-link');

        [$c, $bookPostHtml] = e3sub('customer/book.php', $fx['customer'], 'customer', 'POST', ['action' => 'confirm_booking', 'worker_id' => (string)$fx['worker']]);
        e3check(str_contains($bookPostHtml, 'HTTP_CODE:410') && str_contains($bookPostHtml, 'Hourly booking is no longer available') && !str_contains($bookPostHtml, 'step1Pane'), 'Direct POST to legacy customer/book.php rejected with 410 and no legacy 3-step form');

        // 3b. api/job_action.php rejects specific_quote booking
        [$c, $jobApiOut] = e3sub('api/job_action.php', $fx['worker'], 'worker', 'POST', ['action' => 'accept', 'booking_id' => (string)$bidMixQuote]);
        e3check(str_contains($jobApiOut, 'Specific-service quotation bookings must be managed via quotation_requests.php'), 'api/job_action.php rejects specific_quote booking with clear guidance');

        // 3c. Legacy acceptance is retired while the specific_quote request still accepts.
        [$m1, $m2] = e3concurrent(
            ['legacy_accept', (string)$fx['worker'], (string)$bidMixLeg, '0'],
            ['quote_accept', (string)$fx['customer'], (string)$bidMixQuote, (string)$qidMixQuote]
        );
        $mixLegacy = $m1;
        $mixQuote = $m2;
        e3check($mixLegacy['code'] !== 0 && str_contains($mixLegacy['out'], 'Legacy hourly booking acceptance is retired')
            && $mixQuote['code'] === 0,
            "Legacy accept is rejected while concurrent specific_quote acceptance succeeds ({$m1['out']} | {$m2['out']})");

        // 3d. Accept quote cleanly on a non-conflicting future slot (or check whichever won) and verify full model-aware UI & lifecycle guards
        $pdo->beginTransaction();
        $dateClean = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+9 days')->format('Y-m-d');
        e3login($fx['customer'], 'customer');
        $bidUi = $svc->create([
            'services' => implode(',', [$fx['services'][0], $fx['services'][1]]),
            'worker_id' => (string)$fx['worker'],
            'preferred_at' => $dateClean . ' 10:00:00',
            'description' => 'Phase 3E full UI and lifecycle verification request',
            'barangay' => 'Barangay 1',
            'street' => 'Synthetic Lacson Street',
            'house_or_landmark' => 'Near synthetic landmark',
            'lat' => '10.6765',
            'lng' => '122.9509',
            'pin_confirmed' => '1',
            'request_key' => bin2hex(random_bytes(16)),
        ]);
        e3login($fx['worker'], 'worker');
        $qidUi = $svc->offer($bidUi, [
            'proposed_at' => $dateClean . ' 10:00:00',
            'duration_minutes' => '90',
            'labor' => [$fx['services'][0] => e3labor('500.00'), $fx['services'][1] => e3labor('500.00')],
        ]);
        e3login($fx['customer'], 'customer');
        $svc->accept($bidUi, $qidUi);
        // Stage an unapproved 3rd service revision
        e3login($fx['worker'], 'worker');
        $svc->reviseOffer($bidUi, [
            'revision_note' => 'Staged 3rd service',
            'services' => implode(',', $fx['services']),
            'proposed_at' => $dateClean . ' 10:00:00',
            'duration_minutes' => '120',
            'labor' => [$fx['services'][0] => e3labor('500.00'), $fx['services'][1] => e3labor('500.00'), $fx['services'][2] => e3labor('500.00')],
        ]);
        // Insert a historical legacy_hourly booking for the same customer so mixed-model history & admin views are verified
        $dateHist = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+10 days')->format('Y-m-d');
        $pdo->prepare("INSERT INTO bookings (customer_id, worker_id, category_id, booking_model, status, scheduled_at, estimated_duration_hours, hourly_rate_snapshot, estimated_labor_cost, address, lat, lng) VALUES (?, ?, ?, 'legacy_hourly', 'accepted', ?, 2, 450.00, 900.00, '123 Lacson St', 10.6765, 122.9509)")
            ->execute([$fx['customer'], $fx['worker'], $fx['catId'], $dateHist . ' 10:00:00']);
        $bidHistLeg = (int)$pdo->lastInsertId();
        $createdBids[] = $bidUi;
        $createdBids[] = $bidHistLeg;
        $pdo->commit();

        $stagedName = (string)$pdo->query('SELECT name FROM service_catalog WHERE id = ' . $fx['services'][2])->fetchColumn();
        [$c, $qrListHtml] = e3sub('quotation_requests.php', $fx['customer'], 'customer', 'GET');
        e3check($c === 0 && str_contains($qrListHtml, 'PHP 1,000.00') && !str_contains($qrListHtml, $stagedName), 'quotation_requests.php list shows PHP 1,000.00 accepted total and excludes unapproved staged service');

        [$c, $histHtml] = e3sub('customer/history.php', $fx['customer'], 'customer', 'GET');
        e3check($c === 0, 'customer/history.php exits 0');
        e3check(str_contains($histHtml, 'booking-' . $bidUi) && str_contains($histHtml, 'booking-' . $bidHistLeg), 'customer/history.php renders both specific_quote and legacy_hourly rows');
        e3check(str_contains($histHtml, '3 bookings'), 'customer/history.php shows accurate total count (3 bookings)');
        e3check(str_contains($histHtml, 'quotation_requests.php?id=' . $bidUi) && str_contains($histHtml, '1,000.00') && str_contains($histHtml, '900.00'), 'customer/history.php shows quotation link and accurate totals');
        e3check(!str_contains($histHtml, $stagedName), 'customer/history.php excludes staged service (' . $stagedName . ')');
        e3check(str_contains($histHtml, 'tracking.php?id=' . $bidUi) && str_contains($histHtml, 'Travel &amp; Track'), 'customer/history.php links accepted specific_quote to Phase 4A Travel & Track');

        require_once __DIR__ . '/../includes/booking_reviews.php';
        e3reject(fn() => submitBookingReview($pdo, $fx['customer'], $bidUi, ['punctuality_rating' => '5', 'quality_rating' => '5', 'communication_rating' => '5', 'comment' => 'Attempted review']), 'submitBookingReview() rejects specific_quote booking', 'legacy');

        [$c, $wdashHtml] = e3sub('worker/dashboard.php', $fx['worker'], 'worker', 'GET', [], ['booking_id' => (string)$bidUi]);
        e3check($c === 0 && str_contains($wdashHtml, 'quotation_requests.php?id=' . $bidUi) && !str_contains($wdashHtml, 'Continue Travel') && str_contains($wdashHtml, 'Propose another time'), 'worker/dashboard.php keeps specific_quote rescheduling while hiding legacy travel controls');

        [$c, $wcalHtml] = e3sub('worker/calendar.php', $fx['worker'], 'worker', 'GET');
        e3check($c === 0 && str_contains($wcalHtml, 'quotation_requests.php?id=' . $bidUi), 'worker/calendar.php includes specific_quote booking linked to quotation_requests.php');

        [$c, $abkHtml] = e3sub('admin/bookings.php', $fx['admin'], 'admin', 'GET', [], ['q' => (string)$bidUi]);
        [$cLeg, $abkLegHtml] = e3sub('admin/bookings.php', $fx['admin'], 'admin', 'GET', [], ['q' => (string)$bidHistLeg]);
        e3check($c === 0 && $cLeg === 0 && str_contains($abkHtml, 'quotation_requests.php?id=' . $bidUi) && str_contains($abkHtml, '1,000.00') && !str_contains($abkHtml, $stagedName) && str_contains($abkLegHtml, '900.00'), 'admin/bookings.php displays specific_quote and legacy_hourly bookings with accurate totals and excludes staged service');

        [$c, $chatHtml] = e3sub('chat.php', $fx['customer'], 'customer', 'GET', [], ['booking_id' => (string)$bidUi]);
        e3check($c === 0 && str_contains($chatHtml, 'Booking #' . $bidUi) && !str_contains($chatHtml, $stagedName), 'chat.php loads specific_quote booking without INNER JOIN categories failure');

        [$c, $trkHtml] = e3sub('customer/tracking.php', $fx['customer'], 'customer', 'GET', [], ['id' => (string)$bidUi]);
        e3check($c === 0 && str_contains($trkHtml, 'Specific-Service Travel Readiness') && !str_contains($trkHtml, 'waitingStatusRetry'), 'customer/tracking.php renders specific_quote travel readiness without legacy live tracking UI');

        [$c, $bsOut] = e3sub('api/booking_status.php', $fx['worker'], 'worker', 'GET', [], ['id' => (string)$bidUi]);
        $bsJson = json_decode($bsOut, true);
        e3check($c === 0 && is_array($bsJson) && $bsJson['travel_can_start'] === false && $bsJson['tracking_eligible'] === false, 'api/booking_status.php disables travel_can_start and tracking_eligible for specific_quote');

        [$c, $bkArrOut] = e3sub('api/booking.php', $fx['worker'], 'worker', 'POST', ['action' => 'mark_arrived', 'id' => (string)$bidUi]);
        e3check($c === 0 && str_contains($bkArrOut, 'Specific-service quotation bookings cannot use legacy booking lifecycle actions.'), 'api/booking.php blocks legacy mark_arrived on specific_quote (' . trim($bkArrOut) . ')');

        [$c, $payOut] = e3sub('api/payment_acknowledgment.php', $fx['worker'], 'worker', 'POST', ['action' => 'record_cash', 'booking_id' => (string)$bidUi, 'reported_amount' => '1000.00', 'ajax' => '1']);
        $payJson = json_decode($payOut, true);
        e3check(is_array($payJson) && ($payJson['success'] ?? true) === false && str_contains((string)($payJson['error'] ?? ''), 'Specific-service requests cannot use legacy booking actions'), 'api/payment_acknowledgment.php returns clean 409 domain rejection for specific_quote instead of 500');

        // 3e. Direct complaint API rejection without DB changes
        $compBefore = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE booking_id = {$bidUi}")->fetchColumn();
        [$c, $compOut] = e3sub('api/complaints.php', $fx['customer'], 'customer', 'POST', [
            'action' => 'file',
            'booking_id' => (string)$bidUi,
            'complaint_type' => 'worker_no_show',
            'subject' => 'Attempted specific quote no-show',
            'description' => 'Testing specific_quote complaint rejection with detailed message.',
        ]);
        $compAfter = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE booking_id = {$bidUi}")->fetchColumn();
        e3check(str_contains($compOut, 'HTTP_CODE:422') && str_contains($compOut, 'Specific-service bookings accept general service concerns') && $compAfter === $compBefore, 'api/complaints.php rejects unsupported specific_quote complaint type with HTTP 422 and inserts zero complaint rows');

        // 3f. Revision UI filters out ineligible services for assigned worker
        [$c, $revHtml] = e3sub('quotation_requests.php', $fx['worker'], 'worker', 'GET', [], ['id' => (string)$bidUi]);
        e3check($c === 0 && str_contains($revHtml, 'class="rev-service" value="' . $fx['services'][2] . '"') && !str_contains($revHtml, 'class="rev-service" value="' . $fx['ineligibleSvc'] . '"'), 'Revision form renders eligible service (' . $fx['services'][2] . ') and excludes ineligible service (' . $fx['ineligibleSvc'] . ')');

        // 3g. Logged-out discover.php preserves services & worker into redirect_after_login
        [$c, $guestDiscOut] = e3sub('customer/discover.php', 0, 'guest', 'GET', [], ['services' => $fx['services'][0] . ',' . $fx['services'][1], 'worker_id' => (string)$fx['worker']]);
        e3check(str_contains($guestDiscOut, 'INTENT_TARGET:/Skilledworkers2-backup-20261122/customer/discover.php?worker_id=' . $fx['worker'] . '&services=' . $fx['services'][0] . '%2C' . $fx['services'][1]), 'Logged-out discover.php stores multi-service and worker target across auth');

        // 3h. Registration wording checks with rollout enabled and disabled
        [$c, $regOnHtml] = e3sub('register.php', 0, 'guest', 'GET', [], [], true);
        [$c2, $regOffHtml] = e3sub('register.php', 0, 'guest', 'GET', [], [], false);
        e3check($c === 0 && $c2 === 0 && str_contains($regOnHtml, 'OTP-secured accounts') && str_contains($regOffHtml, 'OTP-secured accounts'), 'register.php renders successfully with rollout enabled and disabled');

        // 3i. Feature flags disabled (FIXITPRO_PHASE3B_TEST=0, FIXITPRO_MULTIPLE_BOOKING_OFFERS=0) preserves scheduling lock & authorized read-only access
        putenv('FIXITPRO_PHASE3B_TEST=0');
        putenv('FIXITPRO_MULTIPLE_BOOKING_OFFERS=0');
        e3check(BookingPricing::specificQuoteEnabled($pdo) === false && AppointmentValidator::schedulingGuardEnabled($pdo) === true, 'AppointmentValidator::schedulingGuardEnabled() stays true when both feature flags are disabled on migrated schema');

        // Read-only links preserved across history, worker dashboard, calendar, and admin bookings
        [$c, $histOffHtml] = e3sub('customer/history.php', $fx['customer'], 'customer', 'GET', [], [], false);
        [$c2, $wdashOffHtml] = e3sub('worker/dashboard.php', $fx['worker'], 'worker', 'GET', [], ['booking_id' => (string)$bidUi], false);
        [$c3, $wcalOffHtml] = e3sub('worker/calendar.php', $fx['worker'], 'worker', 'GET', [], [], false);
        [$c4, $abkOffHtml] = e3sub('admin/bookings.php', $fx['admin'], 'admin', 'GET', [], [], false);
        e3check(
            str_contains($histOffHtml, 'quotation_requests.php?id=' . $bidUi)
            && str_contains($wdashOffHtml, 'quotation_requests.php?id=' . $bidUi)
            && str_contains($wcalOffHtml, 'quotation_requests.php?id=' . $bidUi)
            && str_contains($abkOffHtml, 'quotation_requests.php?id=' . $bidUi),
            'History, worker dashboard, calendar, and admin bookings preserve read-only quotation links when rollout is disabled'
        );

        // Authorized customer read-only view succeeds without mutation forms; foreign user & POST mutations blocked with 403
        [$c, $qrReadOnly] = e3sub('quotation_requests.php', $fx['customer'], 'customer', 'GET', [], ['id' => (string)$bidUi], false);
        e3check($c === 0 && !str_contains($qrReadOnly, 'HTTP_CODE:403') && str_contains($qrReadOnly, 'read-only access') && str_contains($qrReadOnly, 'Quotation history') && !str_contains($qrReadOnly, 'name="action" value="accept"') && !str_contains($qrReadOnly, 'name="action" value="reject"'), 'Authorized customer views existing quotation read-only without mutation forms when rollout is disabled');

        [$c, $qrForeignOff] = e3sub('quotation_requests.php', $fx['otherCustomer'], 'customer', 'GET', [], ['id' => (string)$bidUi], false);
        e3check(str_contains($qrForeignOff, 'HTTP_CODE:403') && !str_contains($qrForeignOff, 'Synthetic Lacson'), 'Foreign customer blocked with HTTP 403 and no private data leak when rollout is disabled');

        [$c, $qrPostOff] = e3sub('quotation_requests.php', $fx['customer'], 'customer', 'POST', ['action' => 'accept', 'quotation_id' => '999999'], ['id' => (string)$bidUi], false);
        e3check(str_contains($qrPostOff, 'HTTP_CODE:403'), 'Direct POST mutation to quotation_requests.php blocked with HTTP 403 when rollout is disabled');

        // Legacy acceptance is rejected irrespective of feature flags; legacy creation remains retired too.
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO bookings (customer_id, worker_id, category_id, booking_model, status, scheduled_at, estimated_duration_hours, hourly_rate_snapshot, estimated_labor_cost, address, lat, lng) VALUES (?, ?, ?, 'legacy_hourly', 'pending', ?, 2, 450.00, 900.00, '123 Lacson St', 10.6765, 122.9509)")
            ->execute([$fx['otherCustomer'], $fx['worker'], $fx['catId'], $dateClean . ' 10:00:00']);
        $bidLegConflict = (int)$pdo->lastInsertId();
        $dateRaceOff = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+11 days')->format('Y-m-d');
        $createdBids[] = $bidLegConflict;
        $pdo->commit();

        $bsvcWorkerOff = new BookingService($pdo, $fx['worker'], 'worker');
        $conflictRow = $pdo->query("SELECT * FROM bookings WHERE id = {$bidLegConflict}")->fetch(PDO::FETCH_ASSOC);
        e3reject(fn() => $bsvcWorkerOff->accept($conflictRow), 'Direct BookingService legacy accept is retired regardless of feature flags', 'retired');
        e3reject(fn() => $bsvcWorkerOff->complete($conflictRow), 'Direct BookingService legacy worker completion is retired', 'retired');
        e3reject(fn() => $bsvcWorkerOff->startTravel($bidLegConflict), 'Direct BookingService legacy travel start is retired', 'retired');
        e3reject(fn() => $bsvcWorkerOff->reschedule($conflictRow, $dateClean . ' 13:00:00'), 'Direct BookingService legacy rescheduling is retired', 'retired');

        [$c, $jobLegacyOut] = e3sub('api/job_action.php', $fx['worker'], 'worker', 'POST', ['action' => 'accept', 'booking_id' => (string)$bidLegConflict]);
        e3check(str_contains($jobLegacyOut, 'HTTP_CODE:410') && str_contains($jobLegacyOut, 'Legacy hourly booking acceptance and decline are retired'), 'Direct api/job_action.php legacy acceptance returns HTTP 410');

        [$rOff1, $rOff2] = e3concurrent(
            ['legacy_create', (string)$fx['customer'], (string)$fx['catId'], (string)$fx['worker']],
            ['legacy_create', (string)$fx['otherCustomer'], (string)$fx['catId'], (string)$fx['worker']],
            false
        );
        $offSucc = ($rOff1['code'] === 0 ? 1 : 0) + ($rOff2['code'] === 0 ? 1 : 0);
        $offFail = ($rOff1['code'] !== 0 ? 1 : 0) + ($rOff2['code'] !== 0 ? 1 : 0);
        e3check($offSucc === 0 && $offFail === 2, "Concurrent legacy creation attempts both fail regardless of feature flags ({$rOff1['out']} | {$rOff2['out']})");

        putenv('FIXITPRO_PHASE3B_TEST=1');
    } finally {
        if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test') {
            throw new RuntimeException('Refusing cleanup outside skilledworker_backupdb_test');
        }
        $allSyntheticBids = $pdo->query("SELECT id FROM bookings WHERE worker_id = {$fx['worker']}")->fetchAll(PDO::FETCH_COLUMN);
        $in = implode(',', array_unique(array_map('intval', array_merge($createdBids, $allSyntheticBids))));
        $qids = $pdo->query("SELECT id FROM booking_quotations WHERE booking_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN);
        $pdo->exec('DROP TRIGGER IF EXISTS trg_3a_item_delete');
        $pdo->exec('DROP TRIGGER IF EXISTS trg_3a_quote_delete');
        $pdo->exec('DROP TRIGGER IF EXISTS trg_3d_qsvc_delete');
        try {
            $pdo->exec("UPDATE bookings SET status = IF(booking_model='specific_quote','quotation_pending','pending'), accepted_quotation_id = NULL, reservation_confirmed_at = NULL WHERE id IN ({$in})");
            $pdo->exec("DELETE FROM booking_status_history WHERE booking_id IN ({$in})");
            if ($qids) {
                $qin = implode(',', array_map('intval', $qids));
                $pdo->exec("DELETE FROM booking_quotation_services WHERE quotation_id IN ({$qin})");
                $pdo->exec("DELETE FROM booking_quotation_items WHERE quotation_id IN ({$qin})");
            }
            $pdo->exec("DELETE FROM booking_quotations WHERE booking_id IN ({$in}) ORDER BY id DESC");
            $pdo->exec("DELETE FROM booking_requested_services WHERE booking_id IN ({$in})");
            $pdo->exec("DELETE FROM bookings WHERE id IN ({$in})");
        } finally {
            $pdo->exec("CREATE TRIGGER trg_3a_item_delete BEFORE DELETE ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20);  SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; END");
            $pdo->exec("CREATE TRIGGER trg_3a_quote_delete BEFORE DELETE ON booking_quotations FOR EACH ROW\nBEGIN\n IF OLD.status<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation history cannot be deleted.'; END IF;\nEND");
            $pdo->exec("CREATE TRIGGER trg_3d_qsvc_delete BEFORE DELETE ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots cannot be deleted.'; END IF; END");
        }
        $userIds = implode(',', array_map('intval', [$fx['customer'], $fx['worker'], $fx['otherCustomer'], $fx['admin']]));
        $pdo->exec("DELETE FROM notifications WHERE user_id IN ({$userIds})");
        $pdo->exec("DELETE FROM worker_specific_service_credentials WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_specific_services WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_services WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_certifications WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_schedule WHERE worker_id = {$fx['profile']}");
        $pdo->exec("DELETE FROM worker_profiles WHERE id = {$fx['profile']}");
        $pdo->exec("DELETE FROM customer_declarations WHERE user_id IN ({$userIds})");
        $pdo->exec("DELETE FROM users WHERE id IN ({$userIds})");
    }
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$devAfter = e3snapshot($devPdo);
$testAfter = e3snapshot($pdo);
$triggersAfter = e3triggers($pdo);
e3check($devBefore === $devAfter, 'Development database skilledworker_backupdb remained 100% untouched');
e3check($testBefore === $testAfter, 'Test database skilledworker_backupdb_test restored to exact pre-test row hashes');
e3check($triggersBefore === $triggersAfter && count($triggersAfter) > 0, 'All database triggers preserved identically (' . count($triggersAfter) . ' triggers)');
echo "ALL PHASE 3E CHECKS PASSED\n";
