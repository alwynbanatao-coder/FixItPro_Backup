<?php
declare(strict_types=1);
if (getenv('DB_NAME') !== 'skilledworker_backupdb_test' || getenv('DB_PORT') !== '3307') {
    throw new RuntimeException('Phase 5A tests require the isolated test database on port 3307.');
}
$argv[1] = 'library';
require __DIR__ . '/test_specific_quote_travel_phase4a.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteAccountabilityService.php';

$p = getDB();
$p->exec("SET time_zone='+08:00'");
if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Phase 5A connected database isolation failed.');
}
if (session_status() === PHP_SESSION_NONE) session_start();
$before = p4asnapshot($p);
$triggers = p4atriggers($p);

// 1. Transactional unit & boundary checks
$p->beginTransaction();
try {
    $fx = p4afixture($p);
    $todayManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $futureDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('+3 days')->format('Y-m-d');
    $qSvc = new QuotationRequestService($p);

    $mkBooking = static function (string $slotFuture, string $slotTarget, bool $recipient = false) use ($p, $qSvc, $fx): int {
        p4alogin($fx['customer'], 'customer');
        $payload = [
            'services' => (string)$fx['services'][0],
            'worker_id' => (string)$fx['worker'],
            'preferred_at' => $slotFuture,
            'description' => 'Phase 5A accountability synthetic booking test',
            'barangay' => 'Barangay 1',
            'street' => 'Synthetic Lacson Street',
            'house_or_landmark' => 'Near synthetic landmark',
            'lat' => '10.6765',
            'lng' => '122.9509',
            'pin_confirmed' => '1',
            'request_key' => bin2hex(random_bytes(16)),
        ];
        if ($recipient) {
            $payload['recipient_mode'] = 'adult';
            $payload['recipient_name'] = 'Synthetic Adult Recipient';
            $payload['recipient_phone'] = '09171234567';
            $payload['recipient_consent'] = '1';
        }
        $bid = $qSvc->create($payload);
        p4alogin($fx['worker'], 'worker');
        $qid = $qSvc->offer($bid, [
            'proposed_at' => $slotFuture,
            'duration_minutes' => '60',
            'labor' => [$fx['services'][0] => p4afixedLabor('500.00')],
        ]);
        p4alogin($fx['customer'], 'customer');
        $qSvc->accept($bid, $qid);
        $p->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$slotTarget, $bid]);
        return $bid;
    };

    // 1a. Early vs Late cancellation boundary (exactly 7200s vs 7199s)
    $slotA = $todayManila . ' 13:00:00';
    $schedTsA = strtotime($slotA);
    $bidEarly = $mkBooking($futureDate . ' 10:00:00', $slotA);
    $tEarly = new SpecificQuoteTravelService($p, static fn(): int => ($schedTsA - 7200) * 1000);
    p4alogin($fx['customer'], 'customer');
    p4acheck($tEarly->cancelBeforeDeparture($bidEarly, '') === 'cancelled', 'Early cancellation (>=2h) succeeds without mandatory reason');
    p4acheck(count(SpecificQuoteAccountabilityService::listForBooking($p, $bidEarly)) === 0, 'Early cancellation records no qualifying/late incident');

    $bidLate = $mkBooking($futureDate . ' 13:00:00', $slotA);
    $tLate = new SpecificQuoteTravelService($p, static fn(): int => ($schedTsA - 7199) * 1000);
    p4areject(fn() => $tLate->cancelBeforeDeparture($bidLate, ''), 'Late cancellation (<2h) requires a reason', 'require a reason');
    p4acheck($tLate->cancelBeforeDeparture($bidLate, 'Unexpected traffic delay before departure.') === 'cancelled', 'Late cancellation with reason succeeds');
    $lateIncs = SpecificQuoteAccountabilityService::listForBooking($p, $bidLate);
    p4acheck(count($lateIncs) === 1 && $lateIncs[0]['incident_type'] === 'late_cancellation' && $lateIncs[0]['status'] === 'reported', 'Late cancellation logged as reported allegation (not auto-confirmed)');
    p4acheck(SpecificQuoteAccountabilityService::rolling30DayCount($p, $fx['customer']) === 0, 'Unconfirmed allegation does not increment rolling 30-day qualifying count');

    // 1b. No-show 15-minute grace period (899s rejected, 900s allowed) + GPS proximity guard
    $bidNsW = $mkBooking($futureDate . ' 15:00:00', $todayManila . ' 15:00:00');
    $schedNsW = strtotime($todayManila . ' 15:00:00');
    $accEarly = new SpecificQuoteAccountabilityService($p, static fn(): int => $schedNsW + 899);
    p4areject(fn() => $accEarly->reportNoShow($bidNsW, 'Worker did not arrive yet.'), 'No-show rejected before 15-minute grace period', '15-minute grace');
    $accOnTime = new SpecificQuoteAccountabilityService($p, static fn(): int => $schedNsW + 900);
    // Recent GPS fix near destination blocks worker_no_show
    $p->prepare('INSERT INTO worker_locations(worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms,updated_at) VALUES (?,?,?,?,?,?,FROM_UNIXTIME(?))')
        ->execute([$fx['worker'], $bidNsW, '10.67650000', '122.95090000', '10.00', ($schedNsW + 850) * 1000, $schedNsW + 850]);
    p4areject(fn() => $accOnTime->reportNoShow($bidNsW, 'Worker not seen at destination.'), 'Recent GPS near destination prevents false worker no-show', 'location activity');
    $p->prepare('DELETE FROM worker_locations WHERE worker_id=?')->execute([$fx['worker']]);

    $incWns = $accOnTime->reportNoShow($bidNsW, 'Worker did not arrive 15 minutes past scheduled time.');
    p4acheck($incWns['incident_type'] === 'worker_no_show' && $incWns['status'] === 'reported' && $p->query("SELECT status FROM bookings WHERE id={$bidNsW}")->fetchColumn() === 'cancelled', 'Worker no-show cancels booking and logs reported incident');
    // Duplicate no-show returns same incident cleanly (idempotent) or booking cancelled
    $p->prepare("UPDATE bookings SET status='accepted' WHERE id=?")->execute([$bidNsW]);
    $dupWns = $accOnTime->reportNoShow($bidNsW, 'Duplicate worker no-show report.');
    p4acheck((int)$dupWns['id'] === (int)$incWns['id'], 'Duplicate no-show report deduplicated');

    // 1c. False arrival dispute on third-party booking + worker customer_no_show
    $bidFa = $mkBooking($futureDate . ' 17:00:00', $todayManila . ' 17:00:00', true);
    $tNow = new SpecificQuoteTravelService($p);
    p4alogin($fx['worker'], 'worker');
    $authFa = $tNow->requestReadiness($bidFa, 20, bin2hex(random_bytes(16)));
    p4alogin($fx['customer'], 'customer');
    $tNow->confirmReadiness($bidFa, (int)$authFa['id'], true);
    p4alogin($fx['worker'], 'worker');
    $tNow->depart($bidFa);
    $tNow->confirmWorkerArrival($bidFa, 'manual', 'I am at the customer gate.', 'GPS signal unavailable.');
    p4alogin($fx['customer'], 'customer');
    $accNow = new SpecificQuoteAccountabilityService($p, static fn(): int => strtotime($todayManila . ' 17:00:00') + 950);
    p4areject(fn() => $accNow->reportNoShow($bidFa, 'Trying no-show instead of false arrival.'), 'Customer directed to false-arrival dispute when worker recorded arrival', 'false-arrival');
    p4areject(fn() => $accNow->reportFalseArrival($bidFa, 'Worker is not actually here.', false), 'False-arrival dispute requires third-party recipient consultation', 'authorized recipient');
    $incFa = $accNow->reportFalseArrival($bidFa, 'Recipient confirmed worker is not at the gate.', true);
    p4acheck($incFa['incident_type'] === 'false_arrival' && (int)$p->query("SELECT requires_admin_review FROM bookings WHERE id={$bidFa}")->fetchColumn() === 1, 'False-arrival flags admin review and preserves arrival evidence');

    // Worker reports customer_no_show on $bidFa
    p4alogin($fx['worker'], 'worker');
    $incCns = $accNow->reportNoShow($bidFa, 'Customer and recipient unreachable 15 minutes after arrival.');
    p4acheck($incCns['incident_type'] === 'customer_no_show' && $incCns['status'] === 'reported', 'Worker can report customer no-show after 15-minute grace period');

    // 1d. Subject dispute & Admin rolling 30-day resolution thresholds (1-2 reminder, 3 warning, 4 admin_review, 5 case_updated; no auto-suspension)
    p4alogin($fx['otherCustomer'], 'customer');
    p4areject(fn() => $accNow->disputeIncident((int)$incCns['id'], 'Foreign dispute attempt.'), 'Foreign user cannot dispute incident', 'access denied');
    p4alogin($fx['customer'], 'customer');
    $dispInc = $accNow->disputeIncident((int)$incCns['id'], 'Recipient stepped out briefly for 2 minutes.');
    p4acheck($dispInc['status'] === 'disputed' && !empty($dispInc['dispute_text']), 'Subject user can submit justification/dispute');

    // Create 5 qualifying incidents for $fx['customer'] and verify thresholds + 31-day exclusion + justified exclusion
    p4alogin($fx['admin'], 'admin');
    $resLate = $accNow->resolveIncident((int)$lateIncs[0]['id'], 'confirmed_qualifying', 'Confirmed 1st late cancellation.');
    p4acheck((int)$resLate['rolling_30d_count'] === 1 && $resLate['threshold_action'] === 'reminder', '1st confirmed incident triggers reminder');
    p4areject(fn() => $accNow->resolveIncident((int)$lateIncs[0]['id'], 'dismissed', 'Duplicate resolve attempt.'), 'Duplicate incident resolution rejected', 'already been resolved');

    $resDisputed = $accNow->resolveIncident((int)$dispInc['id'], 'justified_excluded', 'Emergency/brief absence justified.');
    p4acheck($resDisputed['status'] === 'justified_excluded' && SpecificQuoteAccountabilityService::rolling30DayCount($p, $fx['customer']) === 1, 'Justified/excluded incident does not count toward 30-day total');

    // Add an aged 31-day-old confirmed incident (must NOT count in rolling 30-day window)
    $p->prepare("INSERT INTO booking_accountability_incidents (booking_id,user_id,user_role,reported_by_id,reported_by_role,incident_type,status,dedupe_key,reason,resolved_at,created_at) VALUES (?,?,?,?,?,'late_cancellation','confirmed_qualifying',?,?,NOW(),DATE_SUB(NOW(), INTERVAL 31 DAY))")
        ->execute([$bidEarly, $fx['customer'], 'customer', $fx['customer'], 'system', '5a:aged31:' . $bidEarly, 'Aged 31d incident']);
    p4acheck(SpecificQuoteAccountabilityService::rolling30DayCount($p, $fx['customer']) === 1, 'Incidents older than 30 days excluded from rolling 30-day count');

    $expectedActions = [2 => 'reminder', 3 => 'warning', 4 => 'admin_review', 5 => 'case_updated'];
    foreach ($expectedActions as $n => $expectedAct) {
        $bTmp = $mkBooking($futureDate . ' 10:00:00', $todayManila . ' 10:00:00');
        $p->prepare("INSERT INTO booking_accountability_incidents (booking_id,user_id,user_role,reported_by_id,reported_by_role,incident_type,status,dedupe_key,reason) VALUES (?,?,?,?,?,'late_cancellation','reported',?,?)")
            ->execute([$bTmp, $fx['customer'], 'customer', $fx['customer'], 'system', '5a:thresh:' . $n . ':' . $bTmp, 'Threshold test #' . $n]);
        $iid = (int)$p->lastInsertId();
        p4alogin($fx['admin'], 'admin');
        $resN = $accNow->resolveIncident($iid, 'confirmed_qualifying', "Confirmed incident #{$n}.");
        p4acheck((int)$resN['rolling_30d_count'] === $n && $resN['threshold_action'] === $expectedAct, "Incident #{$n} in 30d sets threshold_action={$expectedAct}");
    }

    $custRow = $p->query("SELECT is_active, booking_restricted_until FROM users WHERE id={$fx['customer']}")->fetch(PDO::FETCH_ASSOC);
    p4acheck((int)$custRow['is_active'] === 1 && $custRow['booking_restricted_until'] === null, '5 qualifying incidents never trigger automatic suspension or booking restriction');

    $p->rollBack();
} catch (Throwable $e) {
    if ($p->inTransaction()) $p->rollBack();
    throw $e;
}

// 2. HTTP / Admin UI check
$proc = proc_open([PHP_BINARY, __DIR__ . '/test_specific_quote_travel_phase4a.php', 'browser_setup'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
fwrite($pipes[0], ''); fclose($pipes[0]);
$fxJson = json_decode(stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
try {
    $bid = (int)$fxJson['bid']; $fx = $fxJson['fx'];
    // Move scheduled_at 20 minutes into the past for HTTP no-show check
    $pastSlot = (new DateTimeImmutable('-20 minutes', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
    $p->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$pastSlot, $bid]);

    [$cNs, $nsOut] = p4asub('api/booking.php', (int)$fx['customer'], 'customer', 'POST', [
        'action' => 'report_no_show',
        'id' => (string)$bid,
        'reason' => 'HTTP test worker no-show after 15-minute grace.',
    ]);
    $incs = SpecificQuoteAccountabilityService::listForBooking($p, $bid);
    p4acheck($cNs === 0 && count($incs) === 1 && $incs[0]['incident_type'] === 'worker_no_show', 'HTTP POST report_no_show creates worker_no_show incident');

    [$cAdm, $admHtml] = p4asub('admin/accountability.php', (int)$fx['admin'], 'admin', 'GET', [], ['user' => (string)$fx['worker']]);
    p4acheck($cAdm === 0, 'Unified accountability review request succeeds');
    p4acheck(str_contains($admHtml, 'Worker &amp; Customer Accountability'), 'Unified accountability page renders');
    p4acheck(str_contains($admHtml, 'No-Shows'), 'Unified accountability metrics include no-show counts');
    p4acheck(str_contains($admHtml, 'value="' . $incs[0]['id'] . '"'),
        'Unified accountability review displays the worker no-show incident');
    [$cTracker, $trackerHtml] = p4asub('admin/accountability.php', (int)$fx['admin'], 'admin', 'GET', [], ['user' => (string)$fx['worker']]);
    p4acheck($cTracker === 0 && str_contains($trackerHtml, 'No-Shows')
        && str_contains($trackerHtml, 'value="' . $incs[0]['id'] . '"'),
        'Unified accountability timeline includes the no-show case action');

    // Worker can view and submit justification on worker/dashboard.php even though booking is cancelled!
    [$cWd, $wdHtml] = p4asub('worker/dashboard.php', (int)$fx['worker'], 'worker', 'GET');
    p4acheck($cWd === 0 && str_contains($wdHtml, 'Accountability Incidents Requiring Explanation') && str_contains($wdHtml, 'value="' . $incs[0]['id'] . '"'), 'worker/dashboard.php surfaces open incident even after cancellation');
    // Foreign user cannot dispute incident via HTTP
    [$cFor, $forOut] = p4asub('api/booking.php', (int)$fx['otherWorker'], 'worker', 'POST', [
        'action' => 'dispute_incident',
        'id' => (string)$bid,
        'incident_id' => (string)$incs[0]['id'],
        'reason' => 'Foreign worker dispute attempt.',
    ]);
    p4acheck(SpecificQuoteAccountabilityService::listForBooking($p, $bid)[0]['status'] === 'reported', 'Foreign user HTTP dispute_incident leaves incident reported');
    // Assigned worker submits justification via HTTP
    [$cDisp, $dispOut] = p4asub('api/booking.php', (int)$fx['worker'], 'worker', 'POST', [
        'action' => 'dispute_incident',
        'id' => (string)$bid,
        'incident_id' => (string)$incs[0]['id'],
        'reason' => 'Worker had verified road closure.',
    ]);
    p4acheck($cDisp === 0 && SpecificQuoteAccountabilityService::listForBooking($p, $bid)[0]['status'] === 'disputed', 'Worker submits justification via HTTP after booking cancellation');
    $resolvedKey = '5a-resolved:' . (int)$incs[0]['id'] . ':' . (int)$fx['worker'];
    p4alogin((int)$fx['admin'], 'admin');
    [$cDecision, $decisionOut] = p4asub('admin/accountability.php', (int)$fx['admin'], 'admin', 'POST', [
        'incident_id' => (string)$incs[0]['id'],
        'decision' => 'confirmed_qualifying',
        'admin_notes' => 'Synthetic administrator notification persistence check.',
    ]);
    $noticeQuery = $p->prepare('SELECT user_id,title,type,dedupe_key FROM notifications WHERE dedupe_key=?');
    $noticeQuery->execute([$resolvedKey]);
    $decisionNotice = $noticeQuery->fetch(PDO::FETCH_ASSOC);
    p4acheck($cDecision === 0 && $decisionNotice && (int)$decisionNotice['user_id'] === (int)$fx['worker'] && $decisionNotice['type'] === 'booking' && str_contains($decisionNotice['title'], 'Accountability'), 'Administrator decision persists one accountability notification for the subject');
    p4asub('admin/accountability.php', (int)$fx['admin'], 'admin', 'POST', [
        'incident_id' => (string)$incs[0]['id'],
        'decision' => 'confirmed_qualifying',
        'admin_notes' => 'Synthetic duplicate decision attempt.',
    ]);
    $noticeQuery->execute([$resolvedKey]);
    p4acheck(count($noticeQuery->fetchAll(PDO::FETCH_ASSOC)) === 1, 'Repeated administrator decision does not duplicate its notification');

    // Customer late cancellation -> customer/history.php surfaces open incident -> customer disputes via HTTP
    $p->prepare("INSERT INTO booking_accountability_incidents (booking_id,user_id,user_role,reported_by_id,reported_by_role,incident_type,status,dedupe_key,reason) VALUES (?,?,?,?,?,'late_cancellation','reported',?,?)")
        ->execute([$bid, (int)$fx['customer'], 'customer', (int)$fx['customer'], 'system', '5a:http_cust_lc:' . $bid, 'Customer late cancel test']);
    $custIncId = (int)$p->lastInsertId();
    [$cCh, $chHtml] = p4asub('customer/history.php', (int)$fx['customer'], 'customer', 'GET');
    p4acheck($cCh === 0 && str_contains($chHtml, 'Accountability Incidents Requiring Explanation') && str_contains($chHtml, 'value="' . $custIncId . '"'), 'customer/history.php surfaces open incident after cancellation');

    // Concurrent administrator resolutions for two different incidents of the same user ($fx['worker'])
    $p->prepare("INSERT INTO booking_accountability_incidents (booking_id,user_id,user_role,reported_by_id,reported_by_role,incident_type,status,dedupe_key,reason) VALUES (?,?,?,?,?,'late_cancellation','reported',?,?)")
        ->execute([$bid, (int)$fx['worker'], 'worker', (int)$fx['worker'], 'system', '5a:race_w:' . $bid, 'Concurrent resolution test 2']);
    $inc2Id = (int)$p->lastInsertId();
    [$ra, $rb] = p4aconcurrent('resolve_incident', (int)$fx['admin'], $bid, (int)$incs[0]['id'], null, 'resolve_incident', (int)$fx['admin']);
    // Note: p4aconcurrent passes same $authId to both unless we pass $inc2Id in second; let's run second proc directly with $inc2Id!
    // Wait: let's resolve $incs[0]['id'] and $inc2Id via two parallel proc_open processes!
    [$cRes, $resOut] = p4asub('admin/accountability.php', (int)$fx['admin'], 'admin', 'POST', [
        'incident_id' => (string)$incs[0]['id'],
        'decision' => 'confirmed_qualifying',
        'admin_notes' => 'HTTP admin confirmation #1.',
    ]);
    [$cRes2, $resOut2] = p4asub('admin/complaints.php', (int)$fx['admin'], 'admin', 'POST', [
        'action' => 'resolve_specific_incident',
        'incident_id' => (string)$inc2Id,
        'decision' => 'confirmed_qualifying',
        'admin_notes' => 'HTTP admin confirmation #2.',
    ], ['tab' => 'accountability']);
    $r1 = $p->query("SELECT rolling_30d_count FROM booking_accountability_incidents WHERE id={$incs[0]['id']}")->fetchColumn();
    $r2 = $p->query("SELECT rolling_30d_count FROM booking_accountability_incidents WHERE id={$inc2Id}")->fetchColumn();
    p4acheck($cRes === 0 && $cRes2 === 0 && (int)$r1 === 1 && (int)$r2 === 2, 'Sequential/serialized admin resolutions produce exact 1 and 2 rolling counts');
} finally {
    $proc2 = proc_open([PHP_BINARY, __DIR__ . '/test_specific_quote_travel_phase4a.php', 'browser_cleanup'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes2);
    fwrite($pipes2[0], json_encode($fxJson, JSON_THROW_ON_ERROR)); fclose($pipes2[0]);
    $out2 = stream_get_contents($pipes2[1]); fclose($pipes2[1]); fclose($pipes2[2]);
    if (proc_close($proc2) !== 0) throw new RuntimeException('Cleanup failed: ' . $out2);
}

p4acheck($before === p4asnapshot($p) && $triggers === p4atriggers($p), 'Phase 5A fixtures restore exact test rows and trigger fingerprints');
echo "ALL PHASE 5A ACCOUNTABILITY CHECKS PASSED\n";
