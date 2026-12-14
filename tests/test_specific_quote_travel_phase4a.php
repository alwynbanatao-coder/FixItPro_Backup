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
require_once __DIR__ . '/../includes/classes/SpecificQuoteTravelService.php';
require_once __DIR__ . '/../db/migration_20261129_02_specific_quote_travel_integrity.php';
require_once __DIR__ . '/../db/migration_20261129_03_specific_quote_travel_delay.php';
require_once __DIR__ . '/../db/migration_20261130_01_specific_quote_mutual_arrival.php';
require_once __DIR__ . '/../includes/customer_profile.php';

function p4acheck(bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('ASSERTION FAILED: ' . $label);
    }
    echo "[PASS] {$label}\n";
}

function p4afixedLabor(string $amount): array {
    return ['method'=>'fixed','amount'=>$amount,'scope_note'=>'Complete all agreed synthetic service tasks'];
}

function p4areject(callable $fn, string $label, ?string $substr = null): void {
    try {
        $fn();
    } catch (Throwable $e) {
        if ($substr !== null && stripos($e->getMessage(), $substr) === false) {
            throw new RuntimeException("ASSERTION FAILED ({$label}): expected '{$substr}', got: " . $e->getMessage());
        }
        echo "[PASS] {$label}\n";
        return;
    }
    throw new RuntimeException('ASSERTION FAILED (expected rejection): ' . $label);
}

function p4alogin(int $uid, string $role): void {
    $_SESSION['user_id'] = $uid;
    $_SESSION['user_role'] = $role;
    $_SESSION['role'] = $role;
    $_SESSION['user_name'] = 'Phase4A ' . $role;
    $_SESSION['csrf_token'] = str_repeat('4', 64);
}

function p4asnapshot(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $rows = $pdo->query("SELECT * FROM `{$t}`")->fetchAll(PDO::FETCH_ASSOC);
        $hashes = array_map(fn($r) => hash('sha256', serialize($r)), $rows);
        sort($hashes);
        $out[$t] = ['count' => count($hashes), 'hash' => hash('sha256', serialize($hashes))];
    }
    return $out;
}

function p4atriggers(PDO $pdo): array {
    return $pdo->query("SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_TIMING, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME")->fetchAll(PDO::FETCH_ASSOC);
}

function p4aDropQuoteDeleteTriggers(PDO $pdo, array $expected): array {
    if (p4atriggers($pdo) !== $expected) {
        throw new RuntimeException('Quotation trigger baseline changed before fixture cleanup; refusing trigger DDL.');
    }
    $names = ['trg_3a_item_delete', 'trg_3a_quote_delete', 'trg_3d_qsvc_delete'];
    $existing = array_fill_keys(array_column($expected, 'TRIGGER_NAME'), true);
    $backup = ['session_sql_mode'=>(string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn(),'triggers'=>[]];
    foreach ($names as $name) {
        if (!isset($existing[$name])) continue;
        $row = $pdo->query('SHOW CREATE TRIGGER `' . $name . '`')->fetch(PDO::FETCH_ASSOC);
        $create = $row['SQL Original Statement'] ?? $row['Create Trigger'] ?? null;
        if (!is_string($create) || !str_contains($create, $name)) {
            throw new RuntimeException('Could not capture the exact definition of ' . $name . '.');
        }
        $mode = $pdo->prepare('SELECT SQL_MODE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?');
        $mode->execute([$name]);
        $backup['triggers'][$name] = ['create'=>$create,'sql_mode'=>(string)$mode->fetchColumn()];
    }
    foreach (array_keys($backup['triggers']) as $name) {
        $pdo->exec('DROP TRIGGER `' . $name . '`');
    }
    return $backup;
}

function p4aRestoreQuoteDeleteTriggers(PDO $pdo, array $backup): void {
    $currentMode = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    try {
        foreach ($backup['triggers'] as $definition) {
            $pdo->exec('SET SESSION sql_mode=' . $pdo->quote($definition['sql_mode']));
            $pdo->exec($definition['create']);
        }
    } finally {
        $pdo->exec('SET SESSION sql_mode=' . $pdo->quote($currentMode));
    }
}

function p4aAssertBrowserFixtureRemoved(PDO $pdo, array $fx, int $bid): void {
    $ids = array_map('intval', [$fx['customer'], $fx['worker'], $fx['otherCustomer'], $fx['otherWorker'], $fx['admin']]);
    $idList = implode(',', $ids);
    $certIds = array_map('intval', $fx['certs'] ?? []);
    $certIdList = implode(',', $certIds ?: [0]);
    $checks = [
        'users' => ["SELECT COUNT(*) FROM users WHERE id IN ({$idList})", []],
        'worker profile' => ['SELECT COUNT(*) FROM worker_profiles WHERE id=?', [(int)$fx['profile']]],
        'worker services' => ['SELECT COUNT(*) FROM worker_specific_services WHERE worker_id=?', [(int)$fx['profile']]],
        'worker credentials' => ['SELECT COUNT(*) FROM worker_specific_service_credentials WHERE worker_id=?', [(int)$fx['profile']]],
        'certifications' => ['SELECT COUNT(*) FROM worker_certifications WHERE worker_id=?', [(int)$fx['profile']]],
        'worker schedule' => ['SELECT COUNT(*) FROM worker_schedule WHERE worker_id=?', [(int)$fx['profile']]],
        'customer declarations' => ["SELECT COUNT(*) FROM customer_declarations WHERE user_id IN ({$idList})", []],
        'bookings' => ["SELECT COUNT(*) FROM bookings WHERE id=? OR customer_id IN ({$idList}) OR worker_id IN ({$idList})", [$bid]],
        'booking history' => ['SELECT COUNT(*) FROM booking_status_history WHERE booking_id=?', [$bid]],
        'requested services' => ['SELECT COUNT(*) FROM booking_requested_services WHERE booking_id=?', [$bid]],
        'schedule preferences' => ['SELECT COUNT(*) FROM booking_scheduling_preferences WHERE booking_id=?', [$bid]],
        'worker schedule exceptions' => ['SELECT COUNT(*) FROM worker_schedule_exceptions WHERE worker_id=?', [(int)$fx['profile']]],
        'quotations' => ['SELECT COUNT(*) FROM booking_quotations WHERE booking_id=?', [$bid]],
        'quotation items' => ['SELECT COUNT(*) FROM booking_quotation_items WHERE booking_id=?', [$bid]],
        'quotation services' => ['SELECT COUNT(*) FROM booking_quotation_services WHERE booking_id=?', [$bid]],
        'travel authorizations' => ['SELECT COUNT(*) FROM booking_travel_authorizations WHERE booking_id=?', [$bid]],
        'complaints' => ['SELECT COUNT(*) FROM complaints WHERE booking_id=?', [$bid]],
        'participant notifications' => ["SELECT COUNT(*) FROM notifications WHERE user_id IN ({$idList})", []],
        'credential-expiry notifications' => ['SELECT COUNT(*) FROM notifications WHERE dedupe_key LIKE ?', ['specific-credential-expired:' . (int)$fx['profile'] . ':%']],
        'credential-expiry audits' => ['SELECT COUNT(*) FROM admin_audit_log WHERE action=\'specific_service.credential_expired\' AND target_type=\'worker_specific_service_credential\' AND target_id IN (' . $certIdList . ')', []],
        'worker locations' => ['SELECT COUNT(*) FROM worker_locations WHERE worker_id=?', [(int)$fx['worker']]],
    ];
    $residuals = [];
    foreach ($checks as $label => [$sql, $params]) {
        $q = $pdo->prepare($sql);
        $q->execute($params);
        if ((int)$q->fetchColumn() !== 0) $residuals[] = $label;
    }
    if ($residuals) {
        throw new RuntimeException('Fixture-owned rows remain after cleanup: ' . implode(', ', $residuals));
    }
}

function p4afixture(PDO $p): array {
    $users = [];
    foreach (['customer', 'worker', 'customer', 'worker', 'admin'] as $role) {
        $p->prepare('INSERT INTO users(name,email,password,role,phone,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,?,1,1,NOW())')
            ->execute(['Synthetic Phase4A', bin2hex(random_bytes(8)) . '@example.test', 'disabled', $role, '09123456789']);
        $users[] = (int)$p->lastInsertId();
    }
    [$customer, $worker, $otherCustomer, $otherWorker, $admin] = $users;
    $p->prepare("UPDATE users SET address='Synthetic Lacson Street',default_barangay='Barangay 1',default_landmark='Near synthetic landmark',default_lat=10.6765,default_lng=122.9509 WHERE id IN (?,?)")
        ->execute([$customer, $otherCustomer]);
    saveCustomerDeclarations($p, $customer, ['adult_declared' => true, 'terms_accepted' => true, 'safety_accepted' => true]);

    $p->prepare("INSERT INTO worker_profiles(user_id,service_lat,service_lng,is_available,accepts_advance_booking,bio,hourly_rate,resume_completed_at,safety_pledge_agreed_at) VALUES (?,10.6765,122.9509,1,1,'Synthetic phase4a bio.',450.00,NOW(),NOW())")
        ->execute([$worker]);
    $profile = (int)$p->lastInsertId();
    for ($d = 0; $d < 7; $d++) {
        $p->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00:00','23:59:00')")->execute([$profile, $d]);
    }
    $serviceRows = $p->query("SELECT id,qualification_class,reference_price_lower,reference_price_unit FROM service_catalog WHERE qualification_class='practical_experience' AND reference_price_unit='Job' AND is_active=1 AND available_for_new_bookings=1 ORDER BY id ASC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
    $services = array_map('intval', array_column($serviceRows, 'id'));
    $prices = array_column($serviceRows, 'reference_price_lower');
    if (count($services) < 3) throw new RuntimeException('Three current Job-unit test services are required.');
    $certs = [];
    foreach ($serviceRows as $serviceRow) {
        $sid = (int)$serviceRow['id'];
        $class = (string)$serviceRow['qualification_class'];
        $p->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date) VALUES (?,'Synthetic Phase4A evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")
            ->execute([$profile, $admin]);
        $cid = (int)$p->lastInsertId();
        $certs[] = $cid;
        $p->prepare("INSERT INTO worker_specific_services(worker_id,service_id,starting_price,starting_price_unit,approval_status,evidence_summary,reviewed_by,reviewed_at,is_active) VALUES (?,?,?,?,'approved','Synthetic review',?,NOW(),1)")
            ->execute([$profile, $sid, $serviceRow['reference_price_lower'], $serviceRow['reference_price_unit'], $admin]);
        $cert = $p->query('SELECT * FROM worker_certifications WHERE id=' . $cid)->fetch();
        $p->prepare("INSERT INTO worker_specific_service_credentials(worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes,credential_fingerprint) VALUES (?,?,?,?,'verified',?,NOW(),'Synthetic relevance',?)")
            ->execute([$profile, $sid, $cid, $class, $admin, WorkerSpecificServiceManagement::fingerprint($cert)]);
    }
    return compact('customer', 'worker', 'otherCustomer', 'otherWorker', 'admin', 'profile', 'services', 'prices', 'certs');
}

function p4asub(string $target, int $uid, string $role, string $method = 'GET', array $post = [], array $get = [], array $headers = []): array {
    $cmd = [PHP_BINARY, __FILE__, 'handler', $target, (string)$uid, $role, $method, json_encode($post), json_encode($get), json_encode($headers)];
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($p);
    return [$code, $out];
}

function p4aconcurrent(string $mode, int $uid, int $bid, int $authId, ?int $otherBid = null, ?string $otherMode = null, ?int $otherUid = null): array {
    $barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p4a_barrier_' . bin2hex(random_bytes(4));
    $p1 = proc_open([PHP_BINARY, __FILE__, 'concurrent', $mode, (string)$uid, (string)$bid, (string)$authId, $barrier, '1'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
    $p2 = proc_open([PHP_BINARY, __FILE__, 'concurrent', $otherMode ?? $mode, (string)($otherUid ?? $uid), (string)($otherBid ?? $bid), (string)$authId, $barrier, '2'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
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
    $headers = json_decode((string)($argv[8] ?? '[]'), true) ?: [];
    if (session_status() === PHP_SESSION_NONE) session_start();
    p4alogin($uid, $role);
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = '/' . $target . ($get ? '?' . http_build_query($get) : '');
    $_SERVER['SCRIPT_NAME'] = '/' . $target;
    foreach ($headers as $key => $value) {
        if (in_array($key, ['HTTP_ACCEPT', 'HTTP_X_REQUESTED_WITH'], true) && is_string($value)) $_SERVER[$key] = $value;
    }
    $_GET = $get;
    $_POST = $method === 'POST' ? array_merge($post, ['csrf_token' => $_SESSION['csrf_token']]) : [];
    chdir(dirname(__DIR__));
    if ($target !== 'api/booking_status.php') {
        register_shutdown_function(static function (): void {
            echo "\nHTTP_CODE:" . http_response_code() . "\nFLASH_ERR:" . ($_SESSION['flash']['error'] ?? '') . "\nFLASH_OK:" . ($_SESSION['flash']['success'] ?? '');
        });
    }
    require dirname(__DIR__) . '/' . $target;
    exit(0);
}

if (($argv[1] ?? '') === 'concurrent') {
    $mode = (string)$argv[2];
    $uid = (int)$argv[3];
    $bid = (int)$argv[4];
    $authId = (int)$argv[5];
    $barrier = (string)$argv[6];
    $slot = (string)$argv[7];
    if (session_status() === PHP_SESSION_NONE) session_start();
    $pdo = getDB();
    $pdo->exec("SET time_zone='+08:00'");
    file_put_contents($barrier . '.' . $slot, 'ready');
    $deadline = microtime(true) + 5.0;
    while (!file_exists($barrier . '.go') && microtime(true) < $deadline) usleep(5000);
    try {
        $travelSvc = new SpecificQuoteTravelService($pdo);
        if ($mode === 'depart') {
            p4alogin($uid, 'worker');
            $travelSvc->depart($bid);
        } elseif ($mode === 'confirm') {
            p4alogin($uid, 'customer');
            $travelSvc->confirmReadiness($bid, $authId, false);
        } elseif ($mode === 'cancel') {
            p4alogin($uid, 'customer');
            $travelSvc->cancelBeforeDeparture($bid, 'Concurrent customer cancellation before departure.');
        } elseif ($mode === 'revision') {
            p4alogin($uid, 'customer');
            (new QuotationRequestService($pdo))->accept($bid, $authId);
        } elseif ($mode === 'arrival_customer') {
            p4alogin($uid, 'customer');
            $travelSvc->confirmCustomerArrival($bid);
        } elseif ($mode === 'emergency_worker') {
            p4alogin($uid, 'worker');
            $travelSvc->emergencyWithdraw($bid, 'Concurrent worker safety withdrawal before arrival.');
        } elseif ($mode === 'arrival_worker_manual') {
            p4alogin($uid, 'worker');
            $travelSvc->confirmWorkerArrival($bid, 'manual', 'I arrived at the agreed destination.', 'GPS signal lost indoors.');
        } elseif ($mode === 'delay_cancel') {
            p4alogin($uid, 'customer');
            $travelSvc->chooseDelayRemedy($bid, 'cancel', 'Concurrent overdue cancellation check.');
        } elseif ($mode === 'start_work') {
            p4alogin($uid, 'worker');
            $travelSvc->startWork($bid);
        } elseif ($mode === 'confirm_completion') {
            p4alogin($uid, 'customer');
            $travelSvc->confirmCompletion($bid, false);
        } elseif ($mode === 'dispute_completion') {
            p4alogin($uid, 'customer');
            $travelSvc->disputeCompletion($bid, 'Concurrent defective work dispute reported.');
        } elseif ($mode === 'resolve_incident') {
            require_once __DIR__ . '/../includes/classes/SpecificQuoteAccountabilityService.php';
            p4alogin($uid, 'admin');
            (new SpecificQuoteAccountabilityService($pdo))->resolveIncident($authId, 'confirmed_qualifying', 'Concurrent admin resolution.');
        } elseif ($mode === 'accept_reschedule') {
            require_once __DIR__ . '/../includes/classes/BookingService.php';
            p4alogin($uid, 'worker');
            $bookingQuery = $pdo->prepare('SELECT * FROM bookings WHERE id=?');
            $bookingQuery->execute([$bid]);
            $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
            if (!$booking) throw new RuntimeException('Rescheduling fixture booking not found.');
            (new BookingService($pdo, $uid, 'worker'))->acceptReschedule($booking);
        }
        echo "OK\n";
        exit(0);
    } catch (Throwable $e) {
        echo "ERR: " . $e->getMessage() . "\n";
        exit(2);
    }
}

if (($argv[1] ?? '') === 'library') return;

if (in_array(($argv[1] ?? ''), ['browser_setup', 'browser_scheduling_setup', 'browser_pending_setup', 'browser_cancel_complaint_setup', 'browser_lifecycle_setup'], true)) {
    $p = getDB();
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Browser fixture isolation failed.');
    $before = p4asnapshot($p);
    $triggers = p4atriggers($p);
    $p->beginTransaction();
    try {
        $fx = p4afixture($p);
        $bid = 0;
        if (in_array(($argv[1] ?? ''), ['browser_setup', 'browser_scheduling_setup'], true)) {
            $future = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+3 days')->format('Y-m-d') . ' 17:00:00';
            $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d') . ' 17:00:00';
            p4alogin($fx['customer'], 'customer');
            $service = new QuotationRequestService($p);
            $bid = $service->create([
                'services' => (string)$fx['services'][0], 'worker_id' => (string)$fx['worker'],
                'preferred_at' => $future, 'description' => 'Synthetic Phase 4A Edge browser travel workflow',
                'barangay' => 'Barangay 1', 'street' => 'Synthetic Lacson Street',
                'house_or_landmark' => 'Near synthetic landmark', 'lat' => '10.6765', 'lng' => '122.9509',
                'pin_confirmed' => '1', 'request_key' => bin2hex(random_bytes(16)),
            ]);
            p4alogin($fx['worker'], 'worker');
            $qid = $service->offer($bid, ['proposed_at' => $future, 'duration_minutes' => '60', 'labor' => [$fx['services'][0] => p4afixedLabor('500')]]);
            p4alogin($fx['customer'], 'customer');
            $service->accept($bid, $qid);
            $scheduledAt = ($argv[1] ?? '') === 'browser_scheduling_setup' ? $future : $today;
            $p->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$scheduledAt, $bid]);
            if (($argv[1] ?? '') === 'browser_scheduling_setup') {
                $p->prepare("INSERT INTO booking_scheduling_preferences (booking_id,scheduling_mode,preferred_date,preferred_period,requested_at,selected_suggestion_at)
                    VALUES (?,'preferred_period',?, 'morning',NULL,?)
                    ON DUPLICATE KEY UPDATE scheduling_mode=VALUES(scheduling_mode),preferred_date=VALUES(preferred_date),
                        preferred_period=VALUES(preferred_period),requested_at=VALUES(requested_at),selected_suggestion_at=VALUES(selected_suggestion_at)")->execute([
                        $bid,
                        (new DateTimeImmutable($scheduledAt, new DateTimeZone('Asia/Manila')))->modify('-1 day')->format('Y-m-d'),
                        $scheduledAt,
                    ]);
                $conflictMessage = "Request #{$bid}: Another appointment was reserved near {$scheduledAt}. You may request a revised offer for another time.";
                $insertNotification = $p->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,'Schedule conflict notice',?,'booking',?)");
                $insertNotification->execute([$fx['customer'], $conflictMessage, "booking:{$bid}:reserved_conflict:{$bid}:customer"]);
                $insertNotification->execute([$fx['worker'], $conflictMessage, "booking:{$bid}:reserved_conflict:{$bid}:worker"]);
                $p->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key)
                    VALUES (?,'Upcoming Appointment May Be Affected',?,'booking',?)")->execute([
                        $fx['worker'],
                        "Synthetic active booking #{$bid} may affect the next appointment. Contact the customer and use the mutual rescheduling workflow if needed; no agreement has changed.",
                        "schedule-overrun-warning:{$bid}:{$bid}",
                    ]);
            }
        } elseif (($argv[1] ?? '') === 'browser_pending_setup') {
            $future = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+5 days')->format('Y-m-d') . ' 17:00:00';
            p4alogin($fx['customer'], 'customer');
            $service = new QuotationRequestService($p);
            $bid = $service->create([
                'services' => implode(',', array_slice($fx['services'], 0, 2)), 'worker_id' => (string)$fx['worker'],
                'preferred_at' => $future, 'description' => 'Synthetic Phase 4A pending cancellation browser workflow',
                'barangay' => 'Barangay 1', 'street' => 'Synthetic Lacson Street',
                'house_or_landmark' => 'Near synthetic landmark', 'lat' => '10.6765', 'lng' => '122.9509',
                'pin_confirmed' => '1', 'request_key' => bin2hex(random_bytes(16)),
            ]);
        } elseif (($argv[1] ?? '') === 'browser_cancel_complaint_setup') {
            $future = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+5 days')->format('Y-m-d') . ' 17:00:00';
            $requestedServices = array_slice($fx['services'], 0, 2);
            p4alogin($fx['customer'], 'customer');
            $service = new QuotationRequestService($p);
            $bid = $service->create([
                'services' => implode(',', $requestedServices), 'worker_id' => (string)$fx['worker'],
                'preferred_at' => $future, 'description' => 'Synthetic pending complaint and cancellation browser workflow',
                'barangay' => 'Barangay 1', 'street' => 'Synthetic Lacson Street',
                'house_or_landmark' => 'Near synthetic landmark', 'lat' => '10.6765', 'lng' => '122.9509',
                'pin_confirmed' => '1', 'request_key' => bin2hex(random_bytes(16)),
            ]);
            p4alogin($fx['worker'], 'worker');
            $qid = $service->offer($bid, [
                'proposed_at' => $future,
                'duration_minutes' => '60',
                'labor' => [$requestedServices[0] => p4afixedLabor('500.00'), $requestedServices[1] => p4afixedLabor($fx['prices'][1])],
            ]);
            $fx['quotation_id'] = $qid;
        } else {
            $class = $p->prepare('SELECT qualification_class FROM service_catalog WHERE id=?');
            $class->execute([$fx['services'][0]]);
            $candidate = $p->prepare("SELECT id FROM service_catalog WHERE qualification_class=? AND is_active=1 AND available_for_new_bookings=1 AND reference_price_lower IS NOT NULL AND reference_price_upper IS NOT NULL AND COALESCE(reference_status,'')<>'pending_reference' AND reference_price_unit='Job' AND id NOT IN (?,?,?) ORDER BY id LIMIT 1");
            $candidate->execute([$class->fetchColumn(), ...$fx['services']]);
            $fx['application_service'] = (int)$candidate->fetchColumn();
            if ($fx['application_service'] < 1) throw new RuntimeException('No same-class synthetic application service is available.');
            $genericCandidates = $p->prepare("SELECT * FROM service_catalog WHERE qualification_class='technical_competency' AND is_active=1 AND available_for_new_bookings=1 AND reference_price_lower IS NOT NULL AND reference_price_upper IS NOT NULL AND COALESCE(reference_status,'')<>'pending_reference' AND id NOT IN (?,?,?) ORDER BY id");
            $genericCandidates->execute($fx['services']);
            foreach ($genericCandidates->fetchAll(PDO::FETCH_ASSOC) as $candidateService) {
                if (WorkerSpecificServiceManagement::regulatedCompetencyPolicy($candidateService) === null) {
                    $fx['application_service_2'] = (int)$candidateService['id'];
                    break;
                }
            }
            if (($fx['application_service_2'] ?? 0) < 1) throw new RuntimeException('No generic technical service is available for a mixed-service test.');
        }
        $p->commit();
        echo json_encode(['before' => $before, 'triggers' => $triggers, 'fx' => $fx, 'bid' => $bid], JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        throw $e;
    }
    exit;
}

if (in_array(($argv[1] ?? ''), ['browser_cleanup', 'browser_recover'], true)) {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $p = getDB();
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Browser cleanup isolation failed.');
    $fx = $data['fx']; $bid = (int)$data['bid'];
    $ids = array_map('intval', [$fx['customer'], $fx['worker'], $fx['otherCustomer'], $fx['otherWorker'], $fx['admin']]);
    $idList = implode(',', $ids);
    $q = $p->query("SELECT COUNT(*) FROM users WHERE id IN ({$idList}) AND name='Synthetic Phase4A'");
    if ((int)$q->fetchColumn() !== 5) throw new RuntimeException('Browser fixture account identity changed; refusing cleanup.');
    $q = $p->prepare("SELECT id FROM bookings WHERE customer_id=? AND worker_id=? AND booking_model='specific_quote' ORDER BY id");
    $q->execute([$fx['customer'], $fx['worker']]);
    $fixtureBookings = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    if (count($fixtureBookings) > 1 || ($bid > 0 && ($fixtureBookings !== [$bid]))) {
        throw new RuntimeException('Browser fixture booking identity changed; refusing cleanup.');
    }
    if ($bid === 0 && $fixtureBookings) $bid = $fixtureBookings[0];
    $quoteQuery = $p->prepare('SELECT id FROM booking_quotations WHERE booking_id=? ORDER BY id DESC');
    $quoteQuery->execute([$bid]);
    $qids = array_map('intval', $quoteQuery->fetchAll(PDO::FETCH_COLUMN));
    $triggerBackup = $qids ? p4aDropQuoteDeleteTriggers($p, $data['triggers']) : [];
    $adminNotificationPatterns = [
        'quote-emergency:' . $bid . ':admin:%',
        'quote-delay-cancel:' . $bid . ':admin:%',
        'quote-completion-disputed:' . $bid . ':admin:%',
    ];
    if ($bid > 0 && (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_accountability_incidents'")->fetchColumn() === 1) {
        $incidentQuery = $p->prepare('SELECT id FROM booking_accountability_incidents WHERE booking_id=?');
        $incidentQuery->execute([$bid]);
        foreach (array_map('intval', $incidentQuery->fetchAll(PDO::FETCH_COLUMN)) as $incidentId) {
            foreach (['5a-noshow', '5a-false-arrival', '5a-dispute', '5a-threshold'] as $prefix) {
                $adminNotificationPatterns[] = $prefix . ':' . $incidentId . ':admin:%';
            }
        }
    }
    if ($bid > 0 && (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_settlements'")->fetchColumn() === 1) {
        $settlementQuery = $p->prepare('SELECT id FROM booking_settlements WHERE booking_id=?');
        $settlementQuery->execute([$bid]);
        foreach (array_map('intval', $settlementQuery->fetchAll(PDO::FETCH_COLUMN)) as $settlementId) {
            $adminNotificationPatterns[] = '5b-settle-disp:' . $settlementId . ':admin';
        }
    }
    $credentialLinks = $p->prepare('SELECT service_id,certification_id FROM worker_specific_service_credentials WHERE worker_id=?');
    $credentialLinks->execute([(int)$fx['profile']]);
    foreach ($credentialLinks->fetchAll(PDO::FETCH_ASSOC) as $link) {
        $adminNotificationPatterns[] = 'specific-credential-expired:' . (int)$fx['profile'] . ':' . (int)$link['service_id'] . ':' . (int)$link['certification_id'] . ':%';
    }
    try {
        $p->prepare('DELETE FROM reviews WHERE booking_id=?')->execute([$bid]);
        $p->prepare('DELETE FROM booking_travel_authorizations WHERE booking_id=?')->execute([$bid]);
        if ((int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_settlements'")->fetchColumn() === 1) {
            $p->prepare('DELETE FROM booking_settlements WHERE booking_id=?')->execute([$bid]);
        }
        $p->prepare('DELETE FROM booking_payment_events WHERE booking_id=?')->execute([$bid]);
        $p->prepare('DELETE FROM booking_payment_acknowledgments WHERE booking_id=?')->execute([$bid]);
        if ((int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_accountability_incidents'")->fetchColumn() === 1) {
            $p->prepare('DELETE FROM booking_accountability_incidents WHERE booking_id=?')->execute([$bid]);
        }
        $p->prepare("UPDATE bookings SET status='quotation_pending',accepted_quotation_id=NULL,reservation_confirmed_at=NULL,travel_started_at=NULL,travel_started_at_ms=NULL WHERE id=?")->execute([$bid]);
        $p->prepare('DELETE FROM booking_status_history WHERE booking_id=?')->execute([$bid]);
        $complaintQuery = $p->prepare('SELECT id FROM complaints WHERE booking_id=?');
        $complaintQuery->execute([$bid]);
        $complaintIds = array_map('intval', $complaintQuery->fetchAll(PDO::FETCH_COLUMN));
        if ($complaintIds) {
            $complaintList = implode(',', $complaintIds);
            $p->exec("DELETE FROM admin_audit_log WHERE target_type='complaint' AND target_id IN ({$complaintList})");
        }
        $p->prepare('DELETE FROM complaints WHERE booking_id=?')->execute([$bid]);
        if ($qids) {
            $in = implode(',', $qids);
            $p->exec("DELETE FROM booking_quotation_services WHERE quotation_id IN ({$in})");
            $p->exec("DELETE FROM booking_quotation_items WHERE quotation_id IN ({$in})");
        }
        // Revision rows reference their predecessor; remove children before the accepted parent.
        $deleteQuote = $p->prepare('DELETE FROM booking_quotations WHERE id=? AND booking_id=?');
        foreach ($qids as $qid) $deleteQuote->execute([$qid, $bid]);
        $p->prepare('DELETE FROM booking_requested_services WHERE booking_id=?')->execute([$bid]);
        $p->prepare('DELETE FROM worker_locations WHERE worker_id=?')->execute([$fx['worker']]);
        $p->prepare('DELETE FROM bookings WHERE id=?')->execute([$bid]);
    } finally {
        if ($triggerBackup) p4aRestoreQuoteDeleteTriggers($p, $triggerBackup);
    }
    foreach ($adminNotificationPatterns as $pattern) {
        $p->prepare('DELETE FROM notifications WHERE dedupe_key LIKE ?')->execute([$pattern]);
    }
    if ($bid > 0) {
        $p->prepare('DELETE FROM booking_notification_outbox WHERE dedupe_key LIKE ? OR dedupe_key LIKE ?')
            ->execute(["booking:{$bid}:5d:%", "booking:{$bid}:5d-escalation:%"]);
    }
    $p->exec("DELETE FROM admin_audit_log WHERE (action LIKE 'accountability.%' OR action LIKE 'settlement.%') AND admin_id IN ({$idList})");
    $p->prepare("DELETE FROM admin_audit_log WHERE action LIKE 'specific_service.%' AND target_type='worker_specific_service' AND target_id=? AND admin_id=?")
        ->execute([$fx['profile'], $fx['admin']]);
    foreach (array_map('intval', $fx['certs'] ?? []) as $certId) {
        $p->prepare("DELETE FROM admin_audit_log WHERE action='specific_service.credential_expired' AND target_type='worker_specific_service_credential' AND target_id=?")
            ->execute([$certId]);
    }
    $p->exec("DELETE FROM notifications WHERE user_id IN ({$idList})");
    $p->prepare('DELETE FROM worker_specific_service_credentials WHERE worker_id=?')->execute([$fx['profile']]);
    $p->prepare('DELETE FROM worker_specific_services WHERE worker_id=?')->execute([$fx['profile']]);
    $p->prepare('DELETE FROM worker_certifications WHERE worker_id=?')->execute([$fx['profile']]);
    $p->prepare('DELETE FROM worker_schedule_exceptions WHERE worker_id=?')->execute([$fx['profile']]);
    $p->prepare('DELETE FROM worker_schedule WHERE worker_id=?')->execute([$fx['profile']]);
    $p->prepare('DELETE FROM worker_profiles WHERE id=?')->execute([$fx['profile']]);
    $p->exec("DELETE FROM customer_declarations WHERE user_id IN ({$idList})");
    $p->exec("DELETE FROM users WHERE id IN ({$idList})");
    if (($argv[1] ?? '') === 'browser_recover') {
        echo "BROWSER_FIXTURE_RECOVERED_WITHOUT_PRIOR_SNAPSHOT\n";
        exit;
    }
    p4aAssertBrowserFixtureRemoved($p, $fx, $bid);
    $after = p4asnapshot($p);
    $triggerAfter = p4atriggers($p);
    if ($data['before'] !== $after || $data['triggers'] !== $triggerAfter) {
        $changed = array_keys(array_filter($after, static fn($snapshot, $table) => $snapshot !== ($data['before'][$table] ?? null), ARRAY_FILTER_USE_BOTH));
        throw new RuntimeException('Browser fixture restoration differs in tables: ' . implode(',', $changed) . '; triggers=' . ($data['triggers'] === $triggerAfter ? 'same' : 'changed'));
    }
    echo "BROWSER_FIXTURE_RESTORED\n";
    exit;
}

if (($argv[1] ?? '') === 'browser_lifecycle_inspect') {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $p = getDB();
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Browser lifecycle inspection isolation failed.');
    $bid = (int)$data['bid']; $fx = $data['fx']; $sid = (int)$fx['application_service'];
    $q = $p->prepare('SELECT approval_status,is_active,starting_price FROM worker_specific_services WHERE worker_id=? AND service_id=?');
    $q->execute([(int)$fx['profile'], $sid]); $application = $q->fetch(PDO::FETCH_ASSOC);
    $q = $p->prepare('SELECT id,status,booking_model,accepted_quotation_id,reservation_confirmed_at,scheduled_at FROM bookings WHERE id=? AND customer_id=? AND worker_id=?');
    $q->execute([$bid, (int)$fx['customer'], (int)$fx['worker']]); $booking = $q->fetch(PDO::FETCH_ASSOC);
    if (!$booking) throw new RuntimeException('Synthetic lifecycle booking not found.');
    $q = $p->prepare('SELECT id,status,total_amount,estimated_duration_minutes FROM booking_quotations WHERE booking_id=? ORDER BY version');
    $q->execute([$bid]); $quotes = $q->fetchAll(PDO::FETCH_ASSOC);
    $q = $p->prepare('SELECT from_status,to_status,actor_role FROM booking_status_history WHERE booking_id=? ORDER BY id');
    $q->execute([$bid]); $history = $q->fetchAll(PDO::FETCH_ASSOC);
    $noticePatterns = ['quote-request:' . $bid];
    foreach ($quotes as $quote) $noticePatterns[] = 'quotation:' . (int)$quote['id'] . ':%';
    $conditions = implode(' OR ', array_fill(0, count($noticePatterns), 'dedupe_key LIKE ?'));
    $q = $p->prepare("SELECT user_id,title,dedupe_key FROM notifications WHERE {$conditions} ORDER BY id");
    $q->execute($noticePatterns); $notifications = $q->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['application' => $application, 'booking' => $booking, 'quotes' => $quotes, 'history' => $history, 'notifications' => $notifications], JSON_THROW_ON_ERROR);
    exit;
}

if (($argv[1] ?? '') === 'browser_report_inspect') {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $p = getDB();
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Browser report inspection isolation failed.');
    $workerId = (int)$data['fx']['worker']; $bid = (int)$data['bid'];
    $q = $p->prepare("SELECT COUNT(*) AS total_jobs,
        SUM(status='completed') AS completed,SUM(status='cancelled') AS cancelled,
        SUM(status='cancelled' AND cancelled_by='worker') AS worker_cancelled,
        SUM(status IN ('accepted','arrived','in_progress')) AS active
        FROM bookings WHERE worker_id=?");
    $q->execute([$workerId]); $workerStats = $q->fetch(PDO::FETCH_ASSOC);
    $q = $p->prepare("SELECT
        COALESCE(SUM(pa.status='confirmed'),0) AS confirmed_count,
        COALESCE(SUM(CASE WHEN pa.status='confirmed' THEN pa.confirmed_amount ELSE 0 END),0) AS confirmed_total,
        COALESCE(SUM(pa.status='pending_customer'),0) AS pending_count,
        COALESCE(SUM(CASE WHEN pa.status='pending_customer' THEN pa.reported_amount ELSE 0 END),0) AS pending_amount,
        COALESCE(SUM(pa.status='disputed'),0) AS disputed_count
        FROM bookings b LEFT JOIN booking_payment_acknowledgments pa ON pa.booking_id=b.id
        WHERE b.worker_id=? AND b.status='completed'");
    $q->execute([$workerId]); $paymentStats = $q->fetch(PDO::FETCH_ASSOC);
    require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
    $published = SpecificQuoteReviewService::publishedWorkerReviewSql($p, 'r');
    $q = $p->prepare("SELECT COUNT(*) AS review_count,COALESCE(AVG(r.rating),0) AS average_rating
        FROM reviews r WHERE r.worker_id=? AND {$published}");
    $q->execute([$workerId]); $reviewStats = $q->fetch(PDO::FETCH_ASSOC);
    $q = $p->prepare("SELECT DATE_FORMAT(updated_at,'%Y-%m') AS month,COUNT(*) AS jobs
        FROM bookings WHERE worker_id=? AND status='completed' AND updated_at>=DATE_SUB(NOW(),INTERVAL 6 MONTH)
        GROUP BY month ORDER BY month");
    $q->execute([$workerId]); $months = $q->fetchAll(PDO::FETCH_ASSOC);
    $adminStats = $p->query("SELECT COUNT(*) AS total_bookings,
        SUM(status='completed') AS completed,
        SUM(status IN ('pending','quotation_pending')) AS pending,
        SUM(status IN ('arrived','in_progress')) AS active_jobs FROM bookings")->fetch(PDO::FETCH_ASSOC);
    $q = $p->prepare('SELECT b.status,b.accepted_quotation_id,q.total_amount FROM bookings b LEFT JOIN booking_quotations q ON q.id=b.accepted_quotation_id WHERE b.id=? AND b.worker_id=?');
    $q->execute([$bid,$workerId]); $booking = $q->fetch(PDO::FETCH_ASSOC);
    if (!$booking) throw new RuntimeException('Synthetic report booking not found.');
    echo json_encode(['worker' => $workerStats, 'payments' => $paymentStats, 'reviews' => $reviewStats,
        'months' => $months, 'admin' => $adminStats, 'booking' => $booking], JSON_THROW_ON_ERROR);
    exit;
}

if (($argv[1] ?? '') === 'browser_schedule_today') {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $p = getDB();
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Browser schedule control isolation failed.');
    $bid = (int)$data['bid']; $fx = $data['fx'];
    $q = $p->prepare("SELECT id FROM bookings WHERE id=? AND customer_id=? AND worker_id=? AND booking_model='specific_quote' AND status='accepted' AND accepted_quotation_id IS NOT NULL");
    $q->execute([$bid, (int)$fx['customer'], (int)$fx['worker']]);
    if (!$q->fetchColumn()) throw new RuntimeException('Accepted synthetic browser booking required.');
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d') . ' 17:00:00';
    $p->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$today, $bid]);
    echo "BROWSER_SCHEDULE_READY\n";
    exit;
}

if (($argv[1] ?? '') === 'browser_scheduling_inspect') {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $p = getDB();
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Scheduling inspection isolation failed.');
    $bid = (int)$data['bid'];
    $fx = $data['fx'];
    $query = $p->prepare('SELECT b.status,b.scheduled_at,b.proposed_time,b.proposal_expires_at,b.reschedule_requested_by,
            b.accepted_quotation_id,q.total_amount
        FROM bookings b LEFT JOIN booking_quotations q ON q.id=b.accepted_quotation_id
        WHERE b.id=? AND b.customer_id=? AND b.worker_id=? AND b.booking_model=\'specific_quote\'');
    $query->execute([$bid, (int)$fx['customer'], (int)$fx['worker']]);
    $booking = $query->fetch(PDO::FETCH_ASSOC);
    if (!$booking) throw new RuntimeException('Synthetic scheduling booking not found.');
    $incident = $p->prepare('SELECT COUNT(*) FROM booking_accountability_incidents WHERE booking_id=?');
    $incident->execute([$bid]);
    $preference = $p->prepare('SELECT scheduling_mode,preferred_date,preferred_period,requested_at,selected_suggestion_at FROM booking_scheduling_preferences WHERE booking_id=?');
    $preference->execute([$bid]);
    echo json_encode(['booking'=>$booking,'accountability_incidents'=>(int)$incident->fetchColumn(),'preference'=>$preference->fetch(PDO::FETCH_ASSOC)], JSON_THROW_ON_ERROR);
    exit;
}

if (($argv[1] ?? '') === 'browser_reschedule_concurrency') {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $p = getDB();
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Reschedule concurrency isolation failed.');
    require_once __DIR__ . '/../includes/classes/BookingService.php';
    $bid = (int)$data['bid'];
    $fx = $data['fx'];
    $bookingQuery = $p->prepare("SELECT * FROM bookings WHERE id=? AND customer_id=? AND worker_id=? AND booking_model='specific_quote' AND status='accepted'");
    $bookingQuery->execute([$bid, (int)$fx['customer'], (int)$fx['worker']]);
    $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
    if (!$booking || empty($booking['accepted_quotation_id'])) throw new RuntimeException('Accepted specific-quote booking required for concurrent rescheduling.');
    $quoteQuery = $p->prepare('SELECT total_amount FROM booking_quotations WHERE id=? AND booking_id=? AND status=\'accepted\'');
    $quoteQuery->execute([(int)$booking['accepted_quotation_id'], $bid]);
    $originalAmount = $quoteQuery->fetchColumn();
    $proposedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+8 days')->format('Y-m-d') . ' 13:00:00';
    p4alogin((int)$fx['customer'], 'customer');
    (new BookingService($p, (int)$fx['customer'], 'customer'))->reschedule($booking, $proposedAt);
    $results = p4aconcurrent('accept_reschedule', (int)$fx['worker'], $bid, 0);
    $successes = count(array_filter($results, static fn(array $result): bool => $result['code'] === 0 && $result['out'] === 'OK'));
    if ($successes !== 1) throw new RuntimeException('Concurrent reschedule acceptance did not produce exactly one successful replacement: ' . json_encode($results));
    $state = $p->prepare('SELECT b.status,b.scheduled_at,b.reschedule_requested_by,b.accepted_quotation_id,q.total_amount
        FROM bookings b JOIN booking_quotations q ON q.id=b.accepted_quotation_id WHERE b.id=?');
    $state->execute([$bid]);
    $final = $state->fetch(PDO::FETCH_ASSOC);
    $incident = $p->prepare('SELECT COUNT(*) FROM booking_accountability_incidents WHERE booking_id=?');
    $incident->execute([$bid]);
    if (!$final || $final['status'] !== 'accepted' || $final['scheduled_at'] !== $proposedAt
        || $final['reschedule_requested_by'] !== null || (int)$final['accepted_quotation_id'] !== (int)$booking['accepted_quotation_id']
        || (string)$final['total_amount'] !== (string)$originalAmount || (int)$incident->fetchColumn() !== 0) {
        throw new RuntimeException('Concurrent rescheduling changed the agreement, failed to replace the slot, or created accountability.');
    }
    echo "PASS: Concurrent mutual acceptance replaced the slot exactly once without changing the accepted quotation or creating an incident.\n";
    exit;
}

if (($argv[1] ?? '') === 'browser_inspect') {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $p = getDB();
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Browser inspection isolation failed.');
    $bid = (int)$data['bid']; $fx = $data['fx'];
    $q = $p->prepare('SELECT status,travel_started_at,travel_started_at_ms FROM bookings WHERE id=? AND customer_id=? AND worker_id=?');
    $q->execute([$bid, (int)$fx['customer'], (int)$fx['worker']]);
    $booking = $q->fetch(PDO::FETCH_ASSOC);
    if (!$booking) throw new RuntimeException('Synthetic browser booking not found.');
    $q = $p->prepare("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=? AND changed_by=? AND actor_role='admin' AND reason LIKE 'Emergency/safety withdrawal:%'");
    $q->execute([$bid, (int)$fx['admin']]);
    $audit = (int)$q->fetchColumn();
    $q = $p->prepare("SELECT COUNT(*) FROM notifications WHERE dedupe_key IN (?,?,?)");
    $q->execute(["quote-emergency:{$bid}:{$fx['customer']}", "quote-emergency:{$bid}:{$fx['worker']}", "quote-emergency:{$bid}:admin:{$fx['admin']}"]);
    echo json_encode(['booking' => $booking, 'admin_audit_events' => $audit, 'notices' => (int)$q->fetchColumn()], JSON_THROW_ON_ERROR);
    exit;
}

if (in_array($argv[1] ?? '', ['browser_make_overdue', 'browser_suspend_worker'], true)) {
    $data = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $p = getDB();
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Browser control isolation failed.');
    $bid = (int)$data['bid']; $fx = $data['fx'];
    $q = $p->prepare("SELECT b.id FROM bookings b JOIN users w ON w.id=b.worker_id WHERE b.id=? AND b.customer_id=? AND b.worker_id=? AND b.status='accepted' AND b.travel_started_at IS NOT NULL AND w.name='Synthetic Phase4A'");
    $q->execute([$bid, (int)$fx['customer'], (int)$fx['worker']]);
    if (!$q->fetchColumn()) throw new RuntimeException('Synthetic browser departed booking required.');
    if ($argv[1] === 'browser_make_overdue') {
        $auth = SpecificQuoteTravelService::latestForBooking($p, $bid);
        if (!$auth || $auth['status'] !== 'departed') throw new RuntimeException('Departed authorization required.');
        $departed = time() - ((int)$auth['estimated_travel_minutes'] + 31) * 60;
        $p->prepare('UPDATE booking_travel_authorizations SET confirmed_at=?,departed_at=? WHERE id=?')
            ->execute([date('Y-m-d H:i:s', $departed - 60), date('Y-m-d H:i:s', $departed), (int)$auth['id']]);
        $p->prepare('UPDATE bookings SET travel_started_at=? WHERE id=?')->execute([date('Y-m-d H:i:s', $departed), $bid]);
    } else {
        $p->prepare('UPDATE users SET is_active=0 WHERE id=? AND name=?')->execute([(int)$fx['worker'], 'Synthetic Phase4A']);
    }
    echo "BROWSER_CONTROL_APPLIED\n";
    exit;
}

$pdo = getDB();
$pdo->exec("SET time_zone='+08:00'");
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Isolation check failed');
}
p4acheck(true, 'Connected to isolated test database (skilledworker_backupdb_test)');
$migrationBefore = $pdo->query("SELECT version,checksum,completed_steps FROM schema_migrations WHERE version IN ('20261129_01_specific_quote_travel_auth','20261129_02_specific_quote_travel_integrity','20261129_03_specific_quote_travel_delay','20261130_01_specific_quote_mutual_arrival') ORDER BY version")->fetchAll(PDO::FETCH_ASSOC);
$hasLaterTravelMigration = (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version IN ('20261130_02_specific_quote_mutual_safety','20261130_03_specific_quote_mutual_completion') AND state='applied'")->fetchColumn() > 0;
if (!$hasLaterTravelMigration) {
    migrateSpecificQuoteMutualArrival($pdo);
}
$migrationAfter = $pdo->query("SELECT version,checksum,completed_steps FROM schema_migrations WHERE version IN ('20261129_01_specific_quote_travel_auth','20261129_02_specific_quote_travel_integrity','20261129_03_specific_quote_travel_delay','20261130_01_specific_quote_mutual_arrival') ORDER BY version")->fetchAll(PDO::FETCH_ASSOC);
p4acheck($migrationBefore === $migrationAfter && count($migrationAfter) === 4
    && hash_equals($migrationAfter[2]['checksum'], hash_file('sha256', __DIR__ . '/../db/migration_20261129_03_specific_quote_travel_delay.php'))
    && hash_equals($migrationAfter[3]['checksum'], hash_file('sha256', __DIR__ . '/../db/migration_20261130_01_specific_quote_mutual_arrival.php')), 'Travel migrations preserve all applied checksums and trusted fingerprints');
if (!$hasLaterTravelMigration) {
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE schema_migrations SET completed_steps=? WHERE version=?')
            ->execute([json_encode(['booking_travel_authorizations' => str_repeat('0', 64)]), '20261130_01_specific_quote_mutual_arrival']);
        $driftProbe = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=skilledworker_backupdb_test;charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $driftProbe->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
        p4areject(fn() => migrateSpecificQuoteMutualArrival($driftProbe), 'Applied migration rejects a mismatched trusted table fingerprint', 'drift');
    } finally {
        $pdo->rollBack();
    }
} else {
    p4acheck(true, 'Post-4B travel schema columns verified via applied later migrations without altering 4B checksum');
}
$installer = file_get_contents(__DIR__ . '/../db/install.sql');
p4acheck(str_contains($installer, 'CREATE TABLE booking_travel_authorizations') && str_contains($installer, 'uq_4a_active_booking') && str_contains($installer, 'ck_4a_auth_state') && str_contains($installer, 'ck_4a_delay_report') && str_contains($installer, 'ck_4b_mutual_arrival'), 'Fresh installer includes travel, delay and mutual arrival constraints');

$devPdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=skilledworker_backupdb;charset=utf8mb4', DB_USER, DB_PASS);
$devBefore = p4asnapshot($devPdo);
$testBefore = p4asnapshot($pdo);
$triggersBefore = p4atriggers($pdo);

$expectedDevEnabled = defined('SPECIFIC_QUOTE_CUTOVER_ENABLED') && SPECIFIC_QUOTE_CUTOVER_ENABLED === true;
p4acheck(SpecificQuoteTravelService::enabled($devPdo) === $expectedDevEnabled, 'SpecificQuoteTravelService matches configured cutover state in development DB');
p4acheck(SpecificQuoteTravelService::enabled($pdo), 'SpecificQuoteTravelService enabled in isolated test DB');

if (session_status() === PHP_SESSION_NONE) session_start();
$qSvc = new QuotationRequestService($pdo);

// 1. Transactional unit & business-rule tests
$pdo->beginTransaction();
try {
    $fx = p4afixture($pdo);
    $todayManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $futureDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+3 days')->format('Y-m-d');

    // Create and accept a future-day booking first
    p4alogin($fx['customer'], 'customer');
    $bidFuture = $qSvc->create([
        'services' => implode(',', [$fx['services'][0], $fx['services'][1]]),
        'worker_id' => (string)$fx['worker'],
        'preferred_at' => $futureDate . ' 10:00:00',
        'description' => 'Phase 4A future booking travel gate test',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
    p4alogin($fx['worker'], 'worker');
    $qidFuture = $qSvc->offer($bidFuture, [
        'proposed_at' => $futureDate . ' 10:00:00',
        'duration_minutes' => '90',
        'labor' => [$fx['services'][0] => p4afixedLabor('500.00'), $fx['services'][1] => p4afixedLabor($fx['prices'][1])],
    ]);
    p4alogin($fx['customer'], 'customer');
    $qSvc->accept($bidFuture, $qidFuture);

    $tSvc = new SpecificQuoteTravelService($pdo);
    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $tSvc->requestReadiness($bidFuture, 25, bin2hex(random_bytes(16))), 'Travel readiness rejected before scheduled appointment day', 'scheduled work date');
    p4areject(fn() => $tSvc->depart($bidFuture), 'Departure without customer authorization rejected', 'confirmation is required');

    // Move scheduled_at to today in Asia/Manila (simulating scheduled appointment day)
    $pdo->prepare("UPDATE bookings SET scheduled_at = ? WHERE id = ?")->execute([$todayManila . ' 17:00:00', $bidFuture]);

    // Foreign user & wrong-role authorization checks
    p4alogin($fx['otherWorker'], 'worker');
    p4areject(fn() => $tSvc->requestReadiness($bidFuture, 25, bin2hex(random_bytes(16))), 'Foreign worker cannot request travel readiness', 'access denied');
    p4alogin($fx['customer'], 'customer');
    p4areject(fn() => $tSvc->requestReadiness($bidFuture, 25, bin2hex(random_bytes(16))), 'Customer cannot request worker travel readiness', 'Unauthorized');

    // Worker requests readiness with ETA; replay idempotency; duplicate rejected
    p4alogin($fx['worker'], 'worker');
    $reqKey = bin2hex(random_bytes(16));
    $auth = $tSvc->requestReadiness($bidFuture, 30, $reqKey);
    p4acheck($auth['status'] === 'requested' && (int)$auth['estimated_travel_minutes'] === 30, 'Worker requested readiness with 30 min ETA');
    p4areject(function () use ($pdo, $auth): void {
        $pdo->prepare("INSERT INTO booking_travel_authorizations (booking_id,quotation_id,worker_id,customer_id,status,estimated_travel_minutes,request_key,request_fingerprint,schedule_snapshot,address_snapshot,lat_snapshot,lng_snapshot,requested_at) SELECT booking_id,quotation_id,worker_id,customer_id,'requested',estimated_travel_minutes,?,request_fingerprint,schedule_snapshot,address_snapshot,lat_snapshot,lng_snapshot,NOW() FROM booking_travel_authorizations WHERE id=?")
            ->execute([bin2hex(random_bytes(16)), (int)$auth['id']]);
    }, 'Database unique key rejects a second active travel authorization');
    p4areject(function () use ($pdo, $auth): void {
        $pdo->prepare("UPDATE booking_travel_authorizations SET status='departed', departed_at=NOW() WHERE id=?")->execute([(int)$auth['id']]);
    }, 'Database state constraint rejects departure without confirmation and millisecond timestamp');
    $replay = $tSvc->requestReadiness($bidFuture, 30, $reqKey);
    p4acheck((int)$replay['id'] === (int)$auth['id'], 'Idempotent replay returns same authorization row');
    p4areject(fn() => $tSvc->requestReadiness($bidFuture, 45, bin2hex(random_bytes(16))), 'Duplicate active readiness request rejected', 'already exists');
    p4areject(fn() => $tSvc->depart($bidFuture), 'Worker cannot depart while readiness is only requested (not confirmed)', 'confirmation is required');

    // Foreign customer cannot confirm
    p4alogin($fx['otherCustomer'], 'customer');
    p4areject(fn() => $tSvc->confirmReadiness($bidFuture, (int)$auth['id'], false), 'Foreign customer cannot confirm readiness', 'access denied');

    // Customer confirms readiness (travel_started_at remains NULL!)
    p4alogin($fx['customer'], 'customer');
    $confirmed = $tSvc->confirmReadiness($bidFuture, (int)$auth['id'], false);
    $bAfterConf = $pdo->query("SELECT travel_started_at, travel_started_at_ms FROM bookings WHERE id = {$bidFuture}")->fetch(PDO::FETCH_ASSOC);
    p4acheck($confirmed['status'] === 'confirmed' && $bAfterConf['travel_started_at'] === null && $bAfterConf['travel_started_at_ms'] === null, 'Customer readiness confirmed while travel_started_at remains NULL before departure');

    // Quotation revision invalidates readiness authorization
    p4alogin($fx['worker'], 'worker');
    $qidRev = $qSvc->reviseOffer($bidFuture, [
        'revision_note' => 'Adding 3rd service and moving slot before departure',
        'services' => implode(',', $fx['services']),
        'proposed_at' => $futureDate . ' 13:00:00',
        'duration_minutes' => '120',
        'labor' => [$fx['services'][0] => p4afixedLabor('500.00'), $fx['services'][1] => p4afixedLabor($fx['prices'][1]), $fx['services'][2] => p4afixedLabor($fx['prices'][2])],
    ]);
    p4alogin($fx['customer'], 'customer');
    $qSvc->accept($bidFuture, $qidRev);
    $authAfterRev = SpecificQuoteTravelService::latestForBooking($pdo, $bidFuture);
    p4acheck($authAfterRev['status'] === 'invalidated', 'Accepted quotation revision invalidates existing travel readiness authorization');
    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $tSvc->depart($bidFuture), 'Stale invalidated readiness cannot authorize departure', 'confirmation is required');
    $pdo->prepare("UPDATE bookings SET scheduled_at = ? WHERE id = ?")->execute([$todayManila . ' 17:00:00', $bidFuture]);

    // Expired worker credential blocks fresh readiness and departure
    $pdo->exec("UPDATE worker_certifications SET expiry_date = CURRENT_DATE - INTERVAL 1 DAY WHERE id = {$fx['certs'][0]}");
    p4areject(fn() => $tSvc->requestReadiness($bidFuture, 20, bin2hex(random_bytes(16))), 'Expired worker credential blocks readiness request', 'credentials');
    $pdo->exec("UPDATE worker_certifications SET expiry_date = CURRENT_DATE + INTERVAL 1 YEAR WHERE id = {$fx['certs'][0]}");

    // Third-party adult recipient readiness enforcement
    p4alogin($fx['customer'], 'customer');
    $bidThird = $qSvc->create([
        'services' => (string)$fx['services'][0],
        'worker_id' => (string)$fx['worker'],
        'preferred_at' => $futureDate . ' 17:00:00',
        'description' => 'Phase 4A authorized third-party recipient readiness test',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'recipient_mode' => 'adult',
        'recipient_name' => 'Synthetic Adult Recipient',
        'recipient_phone' => '09171234567',
        'recipient_consent' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
    // Pre-departure cancellation of $bidFuture frees slot for $bidThird
    $tSvc->cancelBeforeDeparture($bidFuture, 'Customer cancelling prior to departure');
    p4acheck($pdo->query("SELECT status FROM bookings WHERE id = {$bidFuture}")->fetchColumn() === 'cancelled', 'Pre-departure ordinary cancellation succeeds on specific_quote');

    p4alogin($fx['worker'], 'worker');
    $qidThird = $qSvc->offer($bidThird, [
        'proposed_at' => $futureDate . ' 17:00:00',
        'duration_minutes' => '60',
        'labor' => [$fx['services'][0] => p4afixedLabor('500.00')],
    ]);
    p4alogin($fx['customer'], 'customer');
    $qSvc->accept($bidThird, $qidThird);
    $pdo->prepare("UPDATE bookings SET scheduled_at = ? WHERE id = ?")->execute([$todayManila . ' 17:00:00', $bidThird]);
    p4alogin($fx['worker'], 'worker');
    $authThird = $tSvc->requestReadiness($bidThird, 15, bin2hex(random_bytes(16)));
    p4alogin($fx['customer'], 'customer');
    p4areject(fn() => $tSvc->confirmReadiness($bidThird, (int)$authThird['id'], false), 'Third-party recipient booking requires explicit recipient readiness confirmation', 'authorized adult recipient');
    $tSvc->confirmReadiness($bidThird, (int)$authThird['id'], true);
    $confirmedAt = strtotime((string)SpecificQuoteTravelService::latestForBooking($pdo, $bidThird)['confirmed_at']);
    $boundaryAuth = ['status' => 'confirmed', 'confirmed_at' => date('Y-m-d H:i:s', $confirmedAt)];
    p4acheck(!TravelDelayPolicy::readinessExpired($boundaryAuth, $confirmedAt + 14 * 60 + 59)
        && TravelDelayPolicy::readinessExpired($boundaryAuth, $confirmedAt + 15 * 60), 'Readiness renewal begins at the exact 15-minute boundary');

    // Worker departs cleanly; ordinary cancellation blocked post-departure; emergency withdrawal succeeds
    p4alogin($fx['worker'], 'worker');
    $tSvc->depart($bidThird);
    $travelAuth = SpecificQuoteTravelService::latestForBooking($pdo, $bidThird);
    $departedSeconds = strtotime((string)$travelAuth['departed_at']);
    $originalArrival = TravelDelayPolicy::originalArrivalSeconds($travelAuth);
    p4alogin($fx['otherWorker'], 'worker');
    p4areject(fn() => $tSvc->reportEta($bidThird, 40), 'Foreign worker cannot report ETA for this booking', 'access denied');
    p4alogin($fx['customer'], 'customer');
    p4areject(fn() => $tSvc->reportEta($bidThird, 40), 'Customer cannot impersonate worker ETA reporting', 'Unauthorized');
    p4alogin($fx['otherCustomer'], 'customer');
    p4areject(fn() => (new SpecificQuoteTravelService($pdo, static fn(): int => ($originalArrival + 30 * 60) * 1000))->chooseDelayRemedy($bidThird, 'cancel', 'Foreign customer cannot cancel.'), 'Foreign customer cannot use overdue remedy', 'access denied');
    p4alogin($fx['worker'], 'worker');
    $pdo->prepare('UPDATE users SET is_verified=0 WHERE id=?')->execute([$fx['worker']]);
    p4areject(fn() => $tSvc->reportEta($bidThird, 40), 'Worker whose approval was revoked cannot update travel ETA', 'approved');
    $pdo->prepare('UPDATE users SET is_verified=1 WHERE id=?')->execute([$fx['worker']]);
    (new SpecificQuoteTravelService($pdo, static fn(): int => ($departedSeconds + 14 * 60) * 1000))->reportEta($bidThird, 15);
    $delayKey = 'quote-travel-delay:' . $travelAuth['id'] . ':customer';
    $delayCount = fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE dedupe_key='" . $delayKey . "'")->fetchColumn();
    p4acheck($delayCount() === 0, 'Worker ETA 14 minutes beyond original arrival creates no substantial-delay notice');
    $atDelayBoundary = new SpecificQuoteTravelService($pdo, static fn(): int => ($departedSeconds + 15 * 60) * 1000);
    $atDelayBoundary->reportEta($bidThird, 15);
    $atDelayBoundary->reportEta($bidThird, 15);
    p4acheck($delayCount() === 1, 'Worker ETA exactly 15 minutes beyond original arrival notifies once across duplicate updates');
    (new SpecificQuoteTravelService($pdo, static fn(): int => ($departedSeconds + 16 * 60) * 1000))->reportEta($bidThird, 16);
    $updatedAuth = SpecificQuoteTravelService::latestForBooking($pdo, $bidThird);
    p4acheck($delayCount() === 1 && $updatedAuth['reported_expected_arrival_at'] !== null
        && (int)$updatedAuth['estimated_travel_minutes'] === 15, 'Repeated ETA update retains original baseline and deduplicates delay notice');
    p4alogin($fx['customer'], 'customer');
    p4areject(fn() => (new SpecificQuoteTravelService($pdo, static fn(): int => ($originalArrival + 29 * 60 + 59) * 1000))->chooseDelayRemedy($bidThird, 'continue_waiting'), 'Customer remedy unavailable one second before 30-minute boundary', '30 minutes');
    $remedySvc = new SpecificQuoteTravelService($pdo, static fn(): int => ($originalArrival + 30 * 60) * 1000);
    $remedySvc->chooseDelayRemedy($bidThird, 'continue_waiting');
    $remedySvc->chooseDelayRemedy($bidThird, 'request_reschedule', 'Please arrange a mutually agreed new appointment.');
    $remedySvc->chooseDelayRemedy($bidThird, 'request_reschedule', 'Duplicate request should not add a second history event.');
    $rescheduleEvents = (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id={$bidThird} AND reason LIKE 'Customer Requests Rescheduling:%'")->fetchColumn();
    p4acheck($rescheduleEvents === 1 && $pdo->query("SELECT status FROM bookings WHERE id={$bidThird}")->fetchColumn() === 'accepted', 'At 30 minutes customer can continue waiting or request rescheduling without changing the agreement');
    $bDep = $pdo->query("SELECT status, travel_started_at, travel_started_at_ms FROM bookings WHERE id = {$bidThird}")->fetch(PDO::FETCH_ASSOC);
    p4acheck($bDep['status'] === 'accepted' && !empty($bDep['travel_started_at']) && !empty($bDep['travel_started_at_ms']), 'Authorized departure records travel_started_at and travel_started_at_ms');
    p4areject(fn() => $tSvc->cancelBeforeDeparture($bidThird, 'Attempted ordinary cancel after departure'), 'Ordinary cancellation rejected after authorized departure', 'after departure');

    // Legacy arrival & completion still strictly blocked in Phase 4A
    $legacySvc = new BookingService($pdo, $fx['worker'], 'worker');
    p4areject(fn() => $legacySvc->arrived($pdo->query("SELECT * FROM bookings WHERE id = {$bidThird}")->fetch()), 'Mutual arrival remains blocked in Phase 4A', 'legacy');
    p4areject(fn() => $legacySvc->complete($pdo->query("SELECT * FROM bookings WHERE id = {$bidThird}")->fetch()), 'Completion remains blocked in Phase 4A', 'legacy');

    // Emergency / safety withdrawal preserves safe exit path
    p4alogin($fx['customer'], 'customer');
    $pdo->prepare('UPDATE users SET email_verified_at=NULL WHERE id=?')->execute([$fx['customer']]);
    $tSvc->emergencyWithdraw($bidThird, 'Unexpected emergency at destination, must withdraw safely.');
    $bEmerg = $pdo->query("SELECT status, cancelled_by, travel_started_at, travel_started_at_ms FROM bookings WHERE id = {$bidThird}")->fetch(PDO::FETCH_ASSOC);
    $authEmerg = SpecificQuoteTravelService::latestForBooking($pdo, $bidThird);
    p4acheck($bEmerg['status'] === 'cancelled' && $bEmerg['cancelled_by'] === 'customer' && $bEmerg['travel_started_at'] === $bDep['travel_started_at'] && $bEmerg['travel_started_at_ms'] === $bDep['travel_started_at_ms'] && $authEmerg['status'] === 'withdrawn' && !empty($authEmerg['departed_at_ms']), 'Emergency withdrawal preserves departure evidence while lifecycle state ends travel');
    p4areject(fn() => $tSvc->emergencyWithdraw($bidThird, 'Repeated emergency withdrawal attempt.'), 'Duplicate emergency withdrawal cannot record a second cancellation');

    // A suspended participant cannot sign in; an authenticated administrator can record the safety exit.
    $pdo->prepare('UPDATE users SET email_verified_at=NOW() WHERE id=?')->execute([$fx['customer']]);
    $bidAssisted = $qSvc->create([
        'services' => (string)$fx['services'][0], 'worker_id' => (string)$fx['worker'],
        'preferred_at' => $futureDate . ' 10:00:00',
        'description' => 'Synthetic administrator assisted safety withdrawal booking',
        'barangay' => 'Barangay 1', 'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark', 'lat' => '10.6765', 'lng' => '122.9509',
        'pin_confirmed' => '1', 'request_key' => bin2hex(random_bytes(16)),
    ]);
    p4alogin($fx['worker'], 'worker');
    $qidAssisted = $qSvc->offer($bidAssisted, [
        'proposed_at' => $futureDate . ' 10:00:00', 'duration_minutes' => '60',
        'labor' => [$fx['services'][0] => p4afixedLabor('500.00')],
    ]);
    p4alogin($fx['customer'], 'customer');
    $qSvc->accept($bidAssisted, $qidAssisted);
    $pdo->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$todayManila . ' 10:00:00', $bidAssisted]);
    p4alogin($fx['worker'], 'worker');
    $assistedAuth = $tSvc->requestReadiness($bidAssisted, 20, bin2hex(random_bytes(16)));
    p4alogin($fx['customer'], 'customer');
    $tSvc->confirmReadiness($bidAssisted, (int)$assistedAuth['id']);
    $pdo->prepare('UPDATE booking_travel_authorizations SET confirmed_at=DATE_SUB(NOW(),INTERVAL 16 MINUTE) WHERE id=?')->execute([(int)$assistedAuth['id']]);
    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $tSvc->depart($bidAssisted), 'Expired confirmed readiness cannot authorize departure', 'expired');
    $expiredAuth = SpecificQuoteTravelService::latestForBooking($pdo, $bidAssisted);
    p4acheck($expiredAuth['status'] === 'invalidated', 'Expired readiness invalidation persists for renewal');
    $assistedAuth = $tSvc->requestReadiness($bidAssisted, 20, bin2hex(random_bytes(16)));
    p4alogin($fx['customer'], 'customer');
    $tSvc->confirmReadiness($bidAssisted, (int)$assistedAuth['id']);
    $pdo->prepare('UPDATE booking_travel_authorizations SET confirmed_at=DATE_SUB(NOW(),INTERVAL 16 MINUTE) WHERE id=?')->execute([(int)$assistedAuth['id']]);
    p4alogin($fx['worker'], 'worker');
    $renewedDirectly = $tSvc->requestReadiness($bidAssisted, 20, bin2hex(random_bytes(16)));
    p4acheck($renewedDirectly['status'] === 'requested'
        && $pdo->query("SELECT status FROM booking_travel_authorizations WHERE id={$assistedAuth['id']}")->fetchColumn() === 'invalidated',
        'Worker can request fresh customer readiness directly after a confirmation expires');
    p4alogin($fx['customer'], 'customer');
    $tSvc->confirmReadiness($bidAssisted, (int)$renewedDirectly['id']);
    p4alogin($fx['worker'], 'worker');
    $tSvc->depart($bidAssisted);
    $pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$fx['worker']]);
    $pdo->prepare('UPDATE worker_certifications SET expiry_date=CURRENT_DATE - INTERVAL 1 DAY WHERE id=?')->execute([$fx['certs'][0]]);
    p4alogin($fx['admin'], 'admin');
    $tSvc->emergencyWithdraw($bidAssisted, 'Suspended worker requested administrator assisted emergency withdrawal.');
    $assistedBooking = $pdo->query("SELECT status,cancelled_by,travel_started_at FROM bookings WHERE id={$bidAssisted}")->fetch(PDO::FETCH_ASSOC);
    p4acheck($assistedBooking['status'] === 'cancelled' && $assistedBooking['cancelled_by'] === 'admin' && $assistedBooking['travel_started_at'] !== null, 'Administrator-assisted withdrawal releases suspended participant booking despite expired credentials and preserves departure');

    $pdo->prepare('UPDATE users SET is_active=1 WHERE id=?')->execute([$fx['worker']]);
    $pdo->prepare('UPDATE worker_certifications SET expiry_date=CURRENT_DATE + INTERVAL 1 YEAR WHERE id=?')->execute([$fx['certs'][0]]);
    p4alogin($fx['customer'], 'customer');
    $bidDelay = $qSvc->create([
        'services' => (string)$fx['services'][0], 'worker_id' => (string)$fx['worker'],
        'preferred_at' => $futureDate . ' 10:00:00', 'description' => 'Synthetic penalty free overdue arrival cancellation',
        'barangay' => 'Barangay 1', 'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark', 'lat' => '10.6765', 'lng' => '122.9509',
        'pin_confirmed' => '1', 'request_key' => bin2hex(random_bytes(16)),
    ]);
    p4alogin($fx['worker'], 'worker');
    $qidDelay = $qSvc->offer($bidDelay, ['proposed_at' => $futureDate . ' 10:00:00', 'duration_minutes' => '60', 'labor' => [$fx['services'][0] => p4afixedLabor('500.00')]]);
    p4alogin($fx['customer'], 'customer');
    $qSvc->accept($bidDelay, $qidDelay);
    $pdo->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$todayManila . ' 10:00:00', $bidDelay]);
    p4alogin($fx['worker'], 'worker');
    $delayAuth = $tSvc->requestReadiness($bidDelay, 20, bin2hex(random_bytes(16)));
    p4alogin($fx['customer'], 'customer');
    $tSvc->confirmReadiness($bidDelay, (int)$delayAuth['id']);
    p4alogin($fx['worker'], 'worker');
    $tSvc->depart($bidDelay);
    $delayAuth = SpecificQuoteTravelService::latestForBooking($pdo, $bidDelay);
    p4alogin($fx['customer'], 'customer');
    (new SpecificQuoteTravelService($pdo, static fn(): int => (TravelDelayPolicy::originalArrivalSeconds($delayAuth) + 30 * 60) * 1000))
        ->chooseDelayRemedy($bidDelay, 'cancel', 'Arrival overdue; customer elects penalty-free cancellation.');
    $delayCancelled = $pdo->query("SELECT status,travel_started_at,travel_started_at_ms FROM bookings WHERE id={$bidDelay}")->fetch(PDO::FETCH_ASSOC);
    $delayAuthAfter = SpecificQuoteTravelService::latestForBooking($pdo, $bidDelay);
    p4acheck($delayCancelled['status'] === 'cancelled' && $delayCancelled['travel_started_at'] !== null
        && $delayCancelled['travel_started_at_ms'] !== null && $delayAuthAfter['status'] === 'withdrawn'
        && $delayAuthAfter['departed_at'] === $delayAuth['departed_at']
        && $pdo->query("SELECT status FROM booking_quotations WHERE id={$qidDelay}")->fetchColumn() === 'accepted',
        'Penalty-free delay cancellation preserves departure and accepted quotation history while ending tracking');

    $pdo->rollBack();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}

// 2. Committed HTTP & Concurrency verification
$pdo->beginTransaction();
$fx = p4afixture($pdo);
$todayManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
p4alogin($fx['customer'], 'customer');
$bidHttp = $qSvc->create([
    'services' => (string)$fx['services'][0],
    'worker_id' => (string)$fx['worker'],
    'preferred_at' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+2 days')->format('Y-m-d') . ' 17:00:00',
    'description' => 'Phase 4A committed HTTP and concurrency test',
    'barangay' => 'Barangay 1',
    'street' => 'Synthetic Lacson Street',
    'house_or_landmark' => 'Near synthetic landmark',
    'lat' => '10.6765',
    'lng' => '122.9509',
    'pin_confirmed' => '1',
    'request_key' => bin2hex(random_bytes(16)),
]);
p4alogin($fx['worker'], 'worker');
$qidHttp = $qSvc->offer($bidHttp, [
    'proposed_at' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+2 days')->format('Y-m-d') . ' 17:00:00',
    'duration_minutes' => '60',
    'labor' => [$fx['services'][0] => p4afixedLabor('500.00')],
]);
p4alogin($fx['customer'], 'customer');
$qSvc->accept($bidHttp, $qidHttp);
$pdo->prepare("UPDATE bookings SET scheduled_at = ? WHERE id = ?")->execute([$todayManila . ' 17:00:00', $bidHttp]);
$pdo->commit();

try {
    // CSRF invalid rejection on api/booking.php
    $cmdBadCsrf = [PHP_BINARY, '-r', "session_start(); \$_SESSION=['user_id'=>{$fx['worker']},'user_role'=>'worker','csrf_token'=>str_repeat('a',64)]; \$_SERVER['REQUEST_METHOD']='POST'; \$_POST=['action'=>'start_travel','id'=>'{$bidHttp}','csrf_token'=>'bad']; require 'api/booking.php';"];
    $p = proc_open($cmdBadCsrf, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
    fclose($pipes[0]);
    $csrfOut = stream_get_contents($pipes[1]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    p4acheck(str_contains($csrfOut, 'Invalid CSRF token.'), 'CSRF violation blocked on api/booking.php');

    // HTTP POST request_travel_readiness -> confirm_travel_readiness -> concurrent depart
    [$c, $reqOut] = p4asub('api/booking.php', $fx['worker'], 'worker', 'POST', [
        'action' => 'request_travel_readiness',
        'id' => (string)$bidHttp,
        'estimated_travel_minutes' => '25',
        'travel_request_key' => bin2hex(random_bytes(16)),
    ]);
    p4acheck(str_contains($reqOut, 'Customer readiness confirmation requested.'), 'HTTP POST request_travel_readiness succeeds');
    $authRow = SpecificQuoteTravelService::latestForBooking($pdo, $bidHttp);

    // Tracking UI shows readiness confirmation form before departure
    [$c, $trkPre] = p4asub('customer/tracking.php', $fx['customer'], 'customer', 'GET', [], ['id' => (string)$bidHttp]);
    p4acheck($c === 0 && str_contains($trkPre, 'Confirm Worker Readiness for Departure'), 'customer/tracking.php renders readiness confirmation form');

    // A stale confirmation must commit its invalidation before the API reports rejection.
    $originalAddress = (string)$pdo->query("SELECT address FROM bookings WHERE id = {$bidHttp}")->fetchColumn();
    $pdo->prepare('UPDATE bookings SET address=? WHERE id=?')->execute([$originalAddress . ' (changed)', $bidHttp]);
    [$c, $staleConfirmOut] = p4asub('api/booking.php', $fx['customer'], 'customer', 'POST', [
        'action' => 'confirm_travel_readiness', 'id' => (string)$bidHttp, 'auth_id' => (string)$authRow['id'],
    ]);
    $staleRow = SpecificQuoteTravelService::latestForBooking($pdo, $bidHttp);
    p4acheck(str_contains($staleConfirmOut, 'outdated') && $staleRow['status'] === 'invalidated' && !empty($staleRow['invalidated_at']), 'Stale confirmation durably invalidates authorization');
    $pdo->prepare('UPDATE bookings SET address=? WHERE id=?')->execute([$originalAddress, $bidHttp]);
    [$c, $renewOut] = p4asub('api/booking.php', $fx['worker'], 'worker', 'POST', [
        'action' => 'request_travel_readiness', 'id' => (string)$bidHttp,
        'estimated_travel_minutes' => '25', 'travel_request_key' => bin2hex(random_bytes(16)),
    ]);
    $authRow = SpecificQuoteTravelService::latestForBooking($pdo, $bidHttp);
    p4acheck(str_contains($renewOut, 'requested') && $authRow['status'] === 'requested', 'Fresh readiness follows durable invalidation');

    [$c, $confOut] = p4asub('api/booking.php', $fx['customer'], 'customer', 'POST', [
        'action' => 'confirm_travel_readiness',
        'id' => (string)$bidHttp,
        'auth_id' => (string)$authRow['id'],
    ]);
    p4acheck(str_contains($confOut, 'Travel readiness confirmed.'), 'HTTP POST confirm_travel_readiness succeeds');

    $originalReplayAddress = (string)$pdo->query("SELECT address FROM bookings WHERE id = {$bidHttp}")->fetchColumn();
    $pdo->prepare('UPDATE bookings SET address=? WHERE id=?')->execute([$originalReplayAddress . ' (revised)', $bidHttp]);
    [$c, $staleReplayOut] = p4asub('api/booking.php', $fx['customer'], 'customer', 'POST', [
        'action' => 'confirm_travel_readiness', 'id' => (string)$bidHttp, 'auth_id' => (string)$authRow['id'],
    ]);
    $staleReplayRow = SpecificQuoteTravelService::latestForBooking($pdo, $bidHttp);
    p4acheck(str_contains($staleReplayOut, 'outdated') && $staleReplayRow['status'] === 'invalidated', 'Stale confirmed readiness replay durably invalidates authorization');
    $pdo->prepare('UPDATE bookings SET address=? WHERE id=?')->execute([$originalReplayAddress, $bidHttp]);
    [$c, $renewOut] = p4asub('api/booking.php', $fx['worker'], 'worker', 'POST', [
        'action' => 'request_travel_readiness', 'id' => (string)$bidHttp,
        'estimated_travel_minutes' => '25', 'travel_request_key' => bin2hex(random_bytes(16)),
    ]);
    $authRow = SpecificQuoteTravelService::latestForBooking($pdo, $bidHttp);
    [$c, $confOut] = p4asub('api/booking.php', $fx['customer'], 'customer', 'POST', [
        'action' => 'confirm_travel_readiness', 'id' => (string)$bidHttp, 'auth_id' => (string)$authRow['id'],
    ]);
    p4acheck(str_contains($renewOut, 'requested') && str_contains($confOut, 'Travel readiness confirmed.'), 'Fresh readiness follows stale replay invalidation');

    // Check booking_status.php reports travel_can_start=true and tracking_eligible=false before departure
    [$c, $bsPreOut] = p4asub('api/booking_status.php', $fx['worker'], 'worker', 'GET', [], ['id' => (string)$bidHttp]);
    $bsPre = json_decode($bsPreOut, true);
    p4acheck(is_array($bsPre) && $bsPre['travel_can_start'] === true && $bsPre['tracking_eligible'] === false && $bsPre['travel_auth_status'] === 'confirmed', 'api/booking_status.php reflects confirmed readiness prior to departure');

    // A stale departure is rejected while its invalidation and notices commit.
    $originalLat = (string)$pdo->query("SELECT lat FROM bookings WHERE id = {$bidHttp}")->fetchColumn();
    $pdo->prepare('UPDATE bookings SET lat=? WHERE id=?')->execute(['10.67660000', $bidHttp]);
    [$c, $staleDepartOut] = p4asub('api/booking.php', $fx['worker'], 'worker', 'POST', ['action' => 'start_travel', 'id' => (string)$bidHttp]);
    $staleDepartRow = SpecificQuoteTravelService::latestForBooking($pdo, $bidHttp);
    $staleBooking = $pdo->query("SELECT travel_started_at FROM bookings WHERE id = {$bidHttp}")->fetchColumn();
    $invalidNotice = $pdo->query("SELECT COUNT(*) FROM notifications WHERE dedupe_key='quote-travel-inv:{$authRow['id']}:customer'")->fetchColumn();
    p4acheck(str_contains($staleDepartOut, 'no longer valid') && $staleDepartRow['status'] === 'invalidated' && $staleBooking === null && (int)$invalidNotice === 1, 'Stale departure durably invalidates and notifies without starting travel');
    $pdo->prepare('UPDATE bookings SET lat=? WHERE id=?')->execute([$originalLat, $bidHttp]);
    [$c, $renewOut] = p4asub('api/booking.php', $fx['worker'], 'worker', 'POST', [
        'action' => 'request_travel_readiness', 'id' => (string)$bidHttp,
        'estimated_travel_minutes' => '25', 'travel_request_key' => bin2hex(random_bytes(16)),
    ]);
    $authRow = SpecificQuoteTravelService::latestForBooking($pdo, $bidHttp);
    [$c, $confOut] = p4asub('api/booking.php', $fx['customer'], 'customer', 'POST', [
        'action' => 'confirm_travel_readiness', 'id' => (string)$bidHttp, 'auth_id' => (string)$authRow['id'],
    ]);
    p4acheck(str_contains($renewOut, 'requested') && str_contains($confOut, 'confirmed') && $authRow['status'] === 'requested', 'Fresh independent confirmation restores departure eligibility');

    // Concurrent departure race: exactly 1 succeeds and 1 rejects cleanly
    [$d1, $d2] = p4aconcurrent('depart', $fx['worker'], $bidHttp, (int)$authRow['id']);
    $succ = ($d1['code'] === 0 ? 1 : 0) + ($d2['code'] === 0 ? 1 : 0);
    $fail = ($d1['code'] !== 0 ? 1 : 0) + ($d2['code'] !== 0 ? 1 : 0);
    p4acheck($succ === 1 && $fail === 1, "Concurrent departure race: exactly 1 succeeded and 1 rejected ({$d1['out']} | {$d2['out']})");

    // Check booking_status.php and worker/dashboard.php and customer/tracking.php post-departure
    [$c, $bsPostOut] = p4asub('api/booking_status.php', $fx['customer'], 'customer', 'GET', [], ['id' => (string)$bidHttp]);
    $bsPost = json_decode($bsPostOut, true);
    p4acheck(is_array($bsPost) && $bsPost['tracking_eligible'] === true && $bsPost['travel_auth_status'] === 'departed', 'api/booking_status.php enables tracking_eligible after authorized departure');

    [$c, $wdPost] = p4asub('worker/dashboard.php', $fx['worker'], 'worker', 'GET', [], ['booking_id' => (string)$bidHttp]);
    p4acheck($c === 0 && str_contains($wdPost, 'Authorized departure recorded') && str_contains($wdPost, 'Emergency / Safety Withdrawal') && !str_contains($wdPost, "I've Arrived"), 'worker/dashboard.php shows active departed travel without legacy arrival button');

    [$c, $trkPost] = p4asub('customer/tracking.php', $fx['customer'], 'customer', 'GET', [], ['id' => (string)$bidHttp]);
    p4acheck($c === 0 && str_contains($trkPost, 'Specific-Service Travel Active') && str_contains($trkPost, 'Emergency / Safety Withdrawal') && str_contains($trkPost, 'Independently confirm physical arrival'), 'customer/tracking.php renders live travel view with safety exit and independent arrival');

    $departedBooking = $pdo->query("SELECT travel_started_at,travel_started_at_ms FROM bookings WHERE id={$bidHttp}")->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare('UPDATE users SET is_verified=0 WHERE id=?')->execute([$fx['worker']]);
    [$c, $safetyOut] = p4asub('api/booking.php', $fx['worker'], 'worker', 'POST', [
        'action' => 'emergency_withdraw', 'id' => (string)$bidHttp,
        'reason' => 'Worker requires immediate safety withdrawal.',
    ]);
    $safeBooking = $pdo->query("SELECT status,travel_started_at,travel_started_at_ms FROM bookings WHERE id={$bidHttp}")->fetch(PDO::FETCH_ASSOC);
    p4acheck(str_contains($safetyOut, 'withdrawal recorded') && $safeBooking['status'] === 'cancelled' && $safeBooking['travel_started_at'] === $departedBooking['travel_started_at'] && $safeBooking['travel_started_at_ms'] === $departedBooking['travel_started_at_ms'], 'Unverified worker can withdraw without losing departure history');
    [$c, $endedOut] = p4asub('api/booking_status.php', $fx['customer'], 'customer', 'GET', [], ['id' => (string)$bidHttp]);
    $ended = json_decode($endedOut, true);
    p4acheck(is_array($ended) && $ended['tracking_eligible'] === false, 'Tracking terminates through cancelled lifecycle state');

    $pdo->prepare('UPDATE users SET is_verified=1 WHERE id=?')->execute([$fx['worker']]);
    $cleanupBids = [$bidHttp];
    $makeReady = function (int $days, string $time) use ($qSvc, $pdo, $fx, $todayManila, &$cleanupBids): int {
        $future = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+' . $days . ' days')->format('Y-m-d') . ' ' . $time;
        p4alogin($fx['customer'], 'customer');
        $bid = $qSvc->create([
            'services' => (string)$fx['services'][0], 'worker_id' => (string)$fx['worker'],
            'preferred_at' => $future, 'description' => 'Synthetic Phase 4A concurrency booking',
            'barangay' => 'Barangay 1', 'street' => 'Synthetic Lacson Street',
            'house_or_landmark' => 'Near synthetic landmark', 'lat' => '10.6765', 'lng' => '122.9509',
            'pin_confirmed' => '1', 'request_key' => bin2hex(random_bytes(16)),
        ]);
        $cleanupBids[] = $bid;
        p4alogin($fx['worker'], 'worker');
        $qid = $qSvc->offer($bid, ['proposed_at' => $future, 'duration_minutes' => '60', 'labor' => [$fx['services'][0] => p4afixedLabor('500.00')]]);
        p4alogin($fx['customer'], 'customer');
        $qSvc->accept($bid, $qid);
        $pdo->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$todayManila . ' ' . $time, $bid]);
        p4alogin($fx['worker'], 'worker');
        $auth = (new SpecificQuoteTravelService($pdo))->requestReadiness($bid, 20, bin2hex(random_bytes(16)));
        p4alogin($fx['customer'], 'customer');
        (new SpecificQuoteTravelService($pdo))->confirmReadiness($bid, (int)$auth['id']);
        return $bid;
    };
    $bidRaceA = $makeReady(3, '10:00:00');
    $bidRaceB = $makeReady(4, '17:00:00');
    [$r1, $r2] = p4aconcurrent('depart', $fx['worker'], $bidRaceA, 0, $bidRaceB);
    $raceRows = $pdo->query("SELECT id,travel_started_at FROM bookings WHERE id IN ({$bidRaceA},{$bidRaceB})")->fetchAll(PDO::FETCH_ASSOC);
    $winners = array_values(array_filter($raceRows, static fn($row) => $row['travel_started_at'] !== null));
    p4acheck(count($winners) === 1 && ($r1['code'] === 0 xor $r2['code'] === 0), 'Simultaneous departures on different bookings leave exactly one active session');
    $winnerId = (int)$winners[0]['id'];
    $loserId = $winnerId === $bidRaceA ? $bidRaceB : $bidRaceA;
    p4alogin($fx['customer'], 'customer');
    $tSvc->emergencyWithdraw($winnerId, 'Synthetic safety withdrawal to free concurrent worker session.');
    [$r1, $r2] = p4aconcurrent('depart', $fx['worker'], $loserId, 0, null, 'cancel', $fx['customer']);
    $cancelRace = $pdo->query("SELECT status,travel_started_at FROM bookings WHERE id={$loserId}")->fetch(PDO::FETCH_ASSOC);
    p4acheck(($r1['code'] === 0 xor $r2['code'] === 0)
        && (($cancelRace['status'] === 'cancelled' && $cancelRace['travel_started_at'] === null)
            || ($cancelRace['status'] === 'accepted' && $cancelRace['travel_started_at'] !== null)), 'Cancellation versus departure has one winner and coherent booking state');
    if ($cancelRace['status'] === 'accepted') {
        p4alogin($fx['customer'], 'customer');
        $tSvc->emergencyWithdraw($loserId, 'Synthetic safety withdrawal after departure won cancellation race.');
    }

    $bidRevisionRace = $makeReady(5, '10:00:00');
    $revisionFuture = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+7 days')->format('Y-m-d') . ' 10:00:00';
    p4alogin($fx['worker'], 'worker');
    $revisionQid = $qSvc->reviseOffer($bidRevisionRace, [
        'revision_note' => 'Synthetic scope revision racing with departure',
        'services' => (string)$fx['services'][0], 'proposed_at' => $revisionFuture,
        'duration_minutes' => '60', 'labor' => [$fx['services'][0] => p4afixedLabor('550.00')],
    ]);
    [$r1, $r2] = p4aconcurrent('depart', $fx['worker'], $bidRevisionRace, $revisionQid, null, 'revision', $fx['customer']);
    $revisionRace = $pdo->query("SELECT accepted_quotation_id,scheduled_at,travel_started_at FROM bookings WHERE id={$bidRevisionRace}")->fetch(PDO::FETCH_ASSOC);
    $revisionAuth = SpecificQuoteTravelService::latestForBooking($pdo, $bidRevisionRace);
    p4acheck(($r1['code'] === 0 xor $r2['code'] === 0)
        && (($revisionRace['travel_started_at'] !== null && (int)$revisionRace['accepted_quotation_id'] !== $revisionQid && $revisionAuth['status'] === 'departed')
            || ($revisionRace['travel_started_at'] === null && (int)$revisionRace['accepted_quotation_id'] === $revisionQid && $revisionAuth['status'] === 'invalidated')),
        'Revision versus departure has one winner with bound quotation and authorization state');
    if ($revisionRace['travel_started_at'] !== null) {
        p4alogin($fx['customer'], 'customer');
        $tSvc->emergencyWithdraw($bidRevisionRace, 'Synthetic safety withdrawal after departure won revision race.');
    }
} finally {
    if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test') {
        throw new RuntimeException('Refusing cleanup outside skilledworker_backupdb_test');
    }
    $pdo->exec('DROP TRIGGER IF EXISTS trg_3a_item_delete');
    $pdo->exec('DROP TRIGGER IF EXISTS trg_3a_quote_delete');
    $pdo->exec('DROP TRIGGER IF EXISTS trg_3d_qsvc_delete');
    try {
        $allBids = implode(',', array_map('intval', $cleanupBids ?? [$bidHttp]));
        $pdo->exec("DELETE FROM booking_travel_authorizations WHERE booking_id IN ({$allBids})");
        $pdo->exec("UPDATE bookings SET status = 'quotation_pending', accepted_quotation_id = NULL, reservation_confirmed_at = NULL, travel_started_at = NULL, travel_started_at_ms = NULL WHERE id IN ({$allBids})");
        $pdo->exec("DELETE FROM booking_status_history WHERE booking_id IN ({$allBids})");
        $qids = $pdo->query("SELECT id FROM booking_quotations WHERE booking_id IN ({$allBids})")->fetchAll(PDO::FETCH_COLUMN);
        if ($qids) {
            $qin = implode(',', array_map('intval', $qids));
            $pdo->exec("DELETE FROM booking_quotation_services WHERE quotation_id IN ({$qin})");
            $pdo->exec("DELETE FROM booking_quotation_items WHERE quotation_id IN ({$qin})");
        }
        $pdo->exec("DELETE FROM booking_quotations WHERE booking_id IN ({$allBids}) ORDER BY id DESC");
        $pdo->exec("DELETE FROM booking_requested_services WHERE booking_id IN ({$allBids})");
        if ((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_accountability_incidents'")->fetchColumn() === 1) {
            $pdo->exec("DELETE FROM booking_accountability_incidents WHERE booking_id IN ({$allBids})");
        }
        if ((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_settlements'")->fetchColumn() === 1) {
            $pdo->exec("DELETE FROM booking_settlements WHERE booking_id IN ({$allBids})");
        }
        $pdo->exec("DELETE FROM bookings WHERE id IN ({$allBids})");
    } finally {
        $pdo->exec("CREATE TRIGGER trg_3a_item_delete BEFORE DELETE ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20);  SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; END");
        $pdo->exec("CREATE TRIGGER trg_3a_quote_delete BEFORE DELETE ON booking_quotations FOR EACH ROW\nBEGIN\n IF OLD.status<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation history cannot be deleted.'; END IF;\nEND");
        $pdo->exec("CREATE TRIGGER trg_3d_qsvc_delete BEFORE DELETE ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots cannot be deleted.'; END IF; END");
    }
    $userIds = implode(',', array_map('intval', [$fx['customer'], $fx['worker'], $fx['otherCustomer'], $fx['otherWorker'], $fx['admin']]));
    foreach ($cleanupBids ?? [$bidHttp] as $cleanupBid) {
        $pdo->prepare('DELETE FROM notifications WHERE dedupe_key LIKE ?')->execute(['quote-emergency:' . $cleanupBid . ':admin:%']);
    }
    $pdo->exec("DELETE FROM notifications WHERE user_id IN ({$userIds})");
    $pdo->exec("DELETE FROM worker_specific_service_credentials WHERE worker_id = {$fx['profile']}");
    $pdo->exec("DELETE FROM worker_specific_services WHERE worker_id = {$fx['profile']}");
    $pdo->exec("DELETE FROM worker_certifications WHERE worker_id = {$fx['profile']}");
    $pdo->exec("DELETE FROM worker_schedule WHERE worker_id = {$fx['profile']}");
    $pdo->exec("DELETE FROM worker_profiles WHERE id = {$fx['profile']}");
    $pdo->exec("DELETE FROM customer_declarations WHERE user_id IN ({$userIds})");
    $pdo->exec("DELETE FROM users WHERE id IN ({$userIds})");
}

p4acheck($devBefore === p4asnapshot($devPdo), 'Development database skilledworker_backupdb remained 100% untouched');
$testAfter = p4asnapshot($pdo);
if ($testBefore !== $testAfter) {
    $changed = array_keys(array_filter($testAfter, static fn($snapshot, $table) => $snapshot !== ($testBefore[$table] ?? null), ARRAY_FILTER_USE_BOTH));
    throw new RuntimeException('Test database restoration differs in: ' . implode(', ', $changed));
}
p4acheck(true, 'Test database skilledworker_backupdb_test restored to exact pre-test row hashes');
p4acheck($triggersBefore === p4atriggers($pdo) && count($triggersBefore) === 12, 'All 12 database triggers preserved identically');
echo "ALL PHASE 4A CHECKS PASSED\n";
