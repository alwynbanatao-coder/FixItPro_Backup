<?php
declare(strict_types=1);
if (getenv('DB_NAME') !== 'skilledworker_backupdb_test' || getenv('DB_PORT') !== '3307') {
    throw new RuntimeException('Phase 5C tests require the isolated test database on port 3307.');
}
$argv[1] = 'library';
require __DIR__ . '/test_specific_quote_travel_phase4a.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteSettlementService.php';
require_once __DIR__ . '/../includes/classes/SpecificServiceDiscovery.php';
require_once __DIR__ . '/../includes/booking_reviews.php';

$GLOBALS['phase5cProofPaths'] = [];
register_shutdown_function(static function (): void {
    if (!function_exists('deletePrivateUploadFile')) return;
    foreach ($GLOBALS['phase5cProofPaths'] ?? [] as $path) {
        if (is_string($path)) deletePrivateUploadFile($path);
    }
});

function p5cSubmitWithProof(SpecificQuoteTravelService $service, int $bookingId, array $outcomes, string $notes): array {
    $temporary = tempnam(sys_get_temp_dir(), 'phase5c-proof-');
    if ($temporary === false) throw new RuntimeException('Could not create synthetic proof image.');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII=', true);
    if ($png === false || file_put_contents($temporary, $png) === false) {
        @unlink($temporary);
        throw new RuntimeException('Could not write synthetic proof image.');
    }
    try {
        $result = $service->submitCompletionReport($bookingId, $outcomes, $notes, [
            'name' => 'synthetic-proof.png',
            'tmp_name' => $temporary,
            'size' => filesize($temporary),
            'error' => UPLOAD_ERR_OK,
        ]);
        if (is_string($result['worker_completion_evidence'] ?? null)) {
            $GLOBALS['phase5cProofPaths'][] = $result['worker_completion_evidence'];
        }
        return $result;
    } finally {
        @unlink($temporary);
    }
}

$p = getDB();
$p->exec("SET time_zone='+08:00'");
if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Phase 5C connected database isolation failed.');
}
if (session_status() === PHP_SESSION_NONE) session_start();
p4acheck(SpecificQuoteReviewService::schemaReady($p), 'Phase 5C reviews schema ready on test DB');
try {
    QuotationRequestService::quantity('1.000', 'Job');
    throw new RuntimeException('Decimal quantity input unexpectedly passed whole-number validation.');
} catch (DomainException) {
    p4acheck(true, 'User-entered quotation quantities remain whole numbers');
}

$before = p4asnapshot($p);
$triggers = p4atriggers($p);

$p->beginTransaction();
try {
    $fx = p4afixture($p);
    $qSvc = new QuotationRequestService($p);
    $tSvc = new SpecificQuoteTravelService($p);
    $rSvc = new SpecificQuoteReviewService($p);
    $todayManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $futureDate = date('Y-m-d', strtotime('+1 day'));

    $makeStarted = function (string $slot) use ($p, $fx, $qSvc, $tSvc, $todayManila, $futureDate): int {
        p4alogin($fx['customer'], 'customer');
        $bid = $qSvc->create([
            'services' => (string)$fx['services'][0],
            'worker_id' => (string)$fx['worker'],
            'preferred_at' => $futureDate . ' ' . $slot,
            'description' => 'Phase 5C review test booking',
            'barangay' => 'Barangay 1',
            'street' => 'Synthetic Lacson Street',
            'house_or_landmark' => 'Near synthetic landmark',
            'lat' => '10.6765',
            'lng' => '122.9509',
            'pin_confirmed' => '1',
            'request_key' => bin2hex(random_bytes(16)),
        ]);
        p4alogin($fx['worker'], 'worker');
        $qid = $qSvc->offer($bid, [
            'proposed_at' => $futureDate . ' ' . $slot,
            'duration_minutes' => '60',
            'labor' => [$fx['services'][0] => [
                'method' => 'fixed',
                'amount' => '500',
                'scope_note' => 'Complete and inspect the agreed synthetic repair work.',
            ]],
        ]);
        p4alogin($fx['customer'], 'customer');
        $qSvc->accept($bid, $qid);
        $p->prepare('UPDATE bookings SET scheduled_at=? WHERE id=?')->execute([$todayManila . ' ' . $slot, $bid]);
        p4alogin($fx['worker'], 'worker');
        $auth = $tSvc->requestReadiness($bid, 20, bin2hex(random_bytes(16)));
        p4alogin($fx['customer'], 'customer');
        $tSvc->confirmReadiness($bid, (int)$auth['id'], false);
        p4alogin($fx['worker'], 'worker');
        $tSvc->depart($bid);
        $tSvc->confirmWorkerArrival($bid, 'manual', 'Arrived at customer gate.', 'GPS unavailable.');
        p4alogin($fx['customer'], 'customer');
        $tSvc->confirmCustomerArrival($bid, false);
        $tSvc->acknowledgeCustomerSafety($bid, false);
        p4alogin($fx['worker'], 'worker');
        $tSvc->acknowledgeWorkerSafety($bid);
        $tSvc->startWork($bid);
        return $bid;
    };

    // 1. No-work booking excluded from reviews
    p4alogin($fx['customer'], 'customer');
    $bidNoWork = $qSvc->create([
        'services' => (string)$fx['services'][0],
        'worker_id' => (string)$fx['worker'],
        'preferred_at' => $futureDate . ' 08:00:00',
        'description' => 'Phase 5C no-work exclusion test',
        'barangay' => 'Barangay 1',
        'street' => 'Synthetic Lacson Street',
        'house_or_landmark' => 'Near synthetic landmark',
        'lat' => '10.6765',
        'lng' => '122.9509',
        'pin_confirmed' => '1',
        'request_key' => bin2hex(random_bytes(16)),
    ]);
    $p->exec("UPDATE bookings SET status='cancelled', updated_at=NOW() WHERE id={$bidNoWork}");
    p4areject(fn() => $rSvc->submitOrEditReview($bidNoWork, 5, 'No work'), 'No-work booking excluded from reviews', 'actual service work');

    // 2. Customer-first submission -> hidden -> pre-pub edit -> worker submits -> immediate publication -> post-pub edit blocked
    $bid1 = $makeStarted('10:00:00');
    p5cSubmitWithProof($tSvc, $bid1, [$fx['services'][0] => ['status' => 'completed', 'reason' => 'Done']], 'All done.');
    p4alogin($fx['customer'], 'customer');
    $tSvc->confirmCompletion($bid1, false);

    // Eligible immediately without settlement or payment acknowledgment!
    $cRev1 = $rSvc->submitOrEditReview($bid1, 4, 'Good initial work');
    p4acheck((int)$cRev1['is_published'] === 0 && $cRev1['published_at'] === null, 'Customer-first review remains unpublished while counterparty has not submitted');

    // Worker cannot see customer's unpublished review; avg_rating and DSS remain untouched
    $visW = SpecificQuoteReviewService::visibleForParticipant($p, $bid1, 'worker', $fx['worker']);
    p4acheck($visW['counterparty'] === null && $visW['counterparty_submitted'] === true, 'Worker sees submitted flag but not unpublished customer rating/comment');
    $wpAvg = (float)$p->prepare('SELECT avg_rating FROM worker_profiles WHERE user_id=?')->execute([$fx['worker']]) ? (float)$p->query("SELECT avg_rating FROM worker_profiles WHERE user_id={$fx['worker']}")->fetchColumn() : 0.0;
    p4acheck($wpAvg === 0.0, 'Unpublished review does not leak into worker_profiles.avg_rating');
    $dssBefore = SpecificServiceDiscovery::search($p, ['services' => (string)$fx['services'][0], 'date' => $futureDate], 10.6765, 122.9509);
    $dssW = array_values(array_filter($dssBefore['workers'], fn($w) => (int)$w['id'] === (int)$fx['worker']))[0] ?? null;
    p4acheck($dssW !== null && $dssW['review_count'] === 0 && $dssW['avg_rating'] === null, 'Unpublished review does not leak into DSS discovery');

    // Customer edits review before publication
    $cRevEdited = $rSvc->submitOrEditReview($bid1, 5, 'Updated to 5 stars before publication');
    p4acheck((int)$cRevEdited['rating'] === 5 && $cRevEdited['edited_at'] !== null && (int)$cRevEdited['is_published'] === 0, 'Pre-publication edit succeeds');

    // Worker submits review -> both publish immediately!
    p4alogin($fx['worker'], 'worker');
    $wRev1 = $rSvc->submitOrEditReview($bid1, 3, 'Customer was fine');
    p4acheck((int)$wRev1['is_published'] === 1 && $wRev1['published_at'] !== null, 'Both reviews publish immediately when second party submits');

    // Post-publication edit blocked for both
    p4areject(fn() => $rSvc->submitOrEditReview($bid1, 1, 'Late tamper'), 'Worker post-publication edit blocked', 'cannot be edited');
    p4alogin($fx['customer'], 'customer');
    p4areject(fn() => $rSvc->submitOrEditReview($bid1, 1, 'Late tamper'), 'Customer post-publication edit blocked', 'cannot be edited');

    // Verify worker avg_rating & DSS only count customer-to-worker review (5.00), NOT worker-to-customer (3.00)
    $wpAvgAfter = (float)$p->query("SELECT avg_rating FROM worker_profiles WHERE user_id={$fx['worker']}")->fetchColumn();
    p4acheck($wpAvgAfter === 5.0, 'Published worker avg_rating includes only customer-to-worker review (5.00, not worker-to-customer 3)');
    $dssAfter = SpecificServiceDiscovery::search($p, ['services' => (string)$fx['services'][0], 'date' => $futureDate], 10.6765, 122.9509);
    $dssWAfter = array_values(array_filter($dssAfter['workers'], fn($w) => (int)$w['id'] === (int)$fx['worker']))[0] ?? null;
    p4acheck($dssWAfter !== null && $dssWAfter['review_count'] === 1 && $dssWAfter['avg_rating'] === 5.0, 'DSS integrates published specific-quote customer review');

    // 3. Cancelled booking with unresolved completion is rejected; resolved completion opens 7-day window from authoritative event
    $bid2 = $makeStarted('13:00:00');
    p5cSubmitWithProof($tSvc, $bid2, [$fx['services'][0] => ['status' => 'completed', 'reason' => 'Done']], 'Done.');
    $tSvc->emergencyWithdraw($bid2, 'Withdrawn after partial completion report.');
    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $rSvc->submitOrEditReview($bid2, 4, 'Unresolved submitted'), 'Cancelled booking with unresolved submitted completion rejected', 'mutually verified or appropriately resolved');

    // No-work / materials-only admin_resolved settlement without completed service work is rejected
    $bidNoSvc = $makeStarted('15:00:00');
    $tSvc->emergencyWithdraw($bidNoSvc, 'Withdrawn with no completed service.');
    $sSvc = new SpecificQuoteSettlementService($p);
    $setNoSvc = $sSvc->proposeSettlement($bidNoSvc, '100.00', 'withdrawal_adjustment', 'Materials only, no completed service.');
    p4alogin($fx['admin'], 'admin');
    $sSvc->adminResolveSettlement((int)$setNoSvc['id'], '100.00', 'Materials reimbursement only.');
    p4alogin($fx['worker'], 'worker');
    p4areject(fn() => $rSvc->submitOrEditReview($bidNoSvc, 5, 'Materials only'), 'Materials-only settlement without completed service rejected', 'actual service work to have been completed');

    // Resolved completion on cancelled booking: clear unresolved state via customer confirmation -> eligible, worker submits first -> 7-day deadline
    $p->prepare("UPDATE booking_travel_authorizations SET completion_status='confirmed', customer_completion_confirmed_at=DATE_ADD(NOW(), INTERVAL 1 SECOND), completion_verified_at=DATE_ADD(NOW(), INTERVAL 1 SECOND) WHERE booking_id=?")->execute([$bid2]);
    p4alogin($fx['worker'], 'worker');
    $wRev2 = $rSvc->submitOrEditReview($bid2, 4, 'Worker-first review');
    p4acheck((int)$wRev2['is_published'] === 0, 'Worker-first review stays unpublished until customer submits or deadline');

    // Simulate 7-day deadline expiry -> idempotent publishExpiredReviews publishes ONLY worker's review, creates NO automatic customer rating
    $p->prepare('UPDATE reviews SET review_deadline_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE booking_id = ?')->execute([$bid2]);
    $pubCount = SpecificQuoteReviewService::publishExpiredReviews($p, $bid2);
    p4acheck($pubCount === 1 && SpecificQuoteReviewService::publishExpiredReviews($p, $bid2) === 0, 'Deadline publisher is idempotent and publishes only submitted review');
    $cntBid2 = (int)$p->query("SELECT COUNT(*) FROM reviews WHERE booking_id={$bid2}")->fetchColumn();
    p4acheck($cntBid2 === 1, 'Deadline never generates automatic counterparty rating');
    p4alogin($fx['customer'], 'customer');
    p4areject(fn() => $rSvc->submitOrEditReview($bid2, 2, 'Too late'), 'Submission after 7-day deadline rejected', '7-day review window has closed');

    $p->rollBack();
} catch (Throwable $e) {
    if ($p->inTransaction()) $p->rollBack();
    throw $e;
}

// 4. HTTP POST submit_specific_review + UI + DSS endpoint + cleanup
$proc = proc_open([PHP_BINARY, __DIR__ . '/test_specific_quote_travel_phase4a.php', 'browser_setup'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
fwrite($pipes[0], ''); fclose($pipes[0]);
$fxJson = json_decode(stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
try {
    $bid = (int)$fxJson['bid']; $fx = $fxJson['fx'];
    $tSvc = new SpecificQuoteTravelService($p);
    p4alogin((int)$fx['worker'], 'worker');
    $auth = $tSvc->requestReadiness($bid, 20, bin2hex(random_bytes(16)));
    p4alogin((int)$fx['customer'], 'customer');
    $tSvc->confirmReadiness($bid, (int)$auth['id'], false);
    p4alogin((int)$fx['worker'], 'worker');
    $tSvc->depart($bid);
    $tSvc->confirmWorkerArrival($bid, 'manual', 'Arrived at customer gate.', 'GPS unavailable.');
    p4alogin((int)$fx['customer'], 'customer');
    $tSvc->confirmCustomerArrival($bid, false);
    $tSvc->acknowledgeCustomerSafety($bid, false);
    p4alogin((int)$fx['worker'], 'worker');
    $tSvc->acknowledgeWorkerSafety($bid);
    $tSvc->startWork($bid);
    p5cSubmitWithProof($tSvc, $bid, [$fx['services'][0] => ['status' => 'completed', 'reason' => 'Done']], 'Done.');
    p4alogin((int)$fx['customer'], 'customer');
    $tSvc->confirmCompletion($bid, false);

    [$c1] = p4asub('api/booking.php', (int)$fx['customer'], 'customer', 'POST', [
        'action' => 'submit_specific_review', 'id' => (string)$bid, 'rating' => '5', 'comment' => 'Great job!',
    ]);
    p4acheck($c1 === 0, 'HTTP POST submit_specific_review succeeds for customer');

    [$cWGet, $wHtml] = p4asub('worker/dashboard.php', (int)$fx['worker'], 'worker', 'GET', [], ['booking_id' => (string)$bid]);
    p4acheck($cWGet === 0 && !str_contains($wHtml, 'Great job!') && str_contains($wHtml, 'submit_specific_review'), 'Worker dashboard hides unpublished customer feedback and shows review form');

    // Historical accessibility links on customer/history.php, customer/reviews.php, and worker/reports.php
    [$cHist, $histHtml] = p4asub('customer/history.php', (int)$fx['customer'], 'customer', 'GET');
    p4acheck($cHist === 0 && str_contains($histHtml, 'customer/tracking.php?id=' . $bid), 'Customer history links eligible completed specific_quote booking to review panel');
    [$cRevPage, $revPageHtml] = p4asub('customer/reviews.php', (int)$fx['customer'], 'customer', 'GET', [], ['booking_id' => (string)$bid]);
    p4acheck($cRevPage === 0 && !str_contains($revPageHtml, 'not yet available') && str_contains($revPageHtml, 'submit_specific_review'), 'Customer reviews.php supports specific_quote without obsolete unavailable message');
    [$cWRep, $wRepHtml] = p4asub('worker/reports.php', (int)$fx['worker'], 'worker', 'GET');
    p4acheck($cWRep === 0 && str_contains($wRepHtml, 'worker/dashboard.php?booking_id=' . $bid), 'Worker reports.php links eligible completed specific_quote booking to review panel');

    // Unauthorized reply_review / report_review against unpublished customer review must fail silently
    $unpubCustId = (int)$p->query("SELECT id FROM reviews WHERE booking_id={$bid} AND reviewer_role='customer'")->fetchColumn();
    p4asub('worker/reports.php', (int)$fx['worker'], 'worker', 'POST', ['action' => 'reply_review', 'review_id' => (string)$unpubCustId, 'worker_reply' => 'Sneaky reply']);
    p4asub('worker/reports.php', (int)$fx['worker'], 'worker', 'POST', ['action' => 'report_review', 'review_id' => (string)$unpubCustId, 'reason' => 'Sneaky report']);
    $chkUnpub = $p->query("SELECT worker_reply, (SELECT COUNT(*) FROM review_reports WHERE review_id={$unpubCustId}) AS rep_cnt FROM reviews WHERE id={$unpubCustId}")->fetch(PDO::FETCH_ASSOC);
    p4acheck($chkUnpub['worker_reply'] === null && (int)$chkUnpub['rep_cnt'] === 0, 'Worker cannot reply to or report unpublished customer review');

    [$c2] = p4asub('api/booking.php', (int)$fx['worker'], 'worker', 'POST', [
        'action' => 'submit_specific_review', 'id' => (string)$bid, 'rating' => '4', 'comment' => 'Polite customer!',
    ]);
    p4acheck($c2 === 0, 'HTTP POST submit_specific_review succeeds for worker');

    [$cCGet, $cHtml] = p4asub('customer/tracking.php', (int)$fx['customer'], 'customer', 'GET', [], ['id' => (string)$bid]);
    p4acheck($cCGet === 0 && str_contains($cHtml, 'Polite customer!'), 'Customer tracking shows published worker review after both submit');

    // Admin hide_review recalculates avg_rating cleanly
    $custRevId = (int)$p->query("SELECT id FROM reviews WHERE booking_id={$bid} AND reviewer_role='customer'")->fetchColumn();
    p4acheck($custRevId > 0, 'Published customer review exists for moderation');
    $ajaxHeaders = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
    [$reportCode, $reportBody] = p4asub('worker/reports.php', (int)$fx['worker'], 'worker', 'POST',
        ['action' => 'report_review', 'review_id' => (string)$custRevId, 'reason' => 'Synthetic published review report'], [], $ajaxHeaders);
    [$repeatCode, $repeatBody] = p4asub('worker/reports.php', (int)$fx['worker'], 'worker', 'POST',
        ['action' => 'report_review', 'review_id' => (string)$custRevId, 'reason' => 'Synthetic published review report'], [], $ajaxHeaders);
    $reportCount = (int)$p->query("SELECT COUNT(*) FROM review_reports WHERE review_id={$custRevId} AND reported_by=" . (int)$fx['worker'])->fetchColumn();
    p4acheck($reportCode === 0 && $repeatCode === 0 && str_contains($reportBody, '"success":true')
        && str_contains($repeatBody, '"success":true') && $reportCount === 1,
        'AJAX published review report succeeds and duplicate retry creates one pending report');
} finally {
    $proc2 = proc_open([PHP_BINARY, __DIR__ . '/test_specific_quote_travel_phase4a.php', 'browser_cleanup'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes2);
    fwrite($pipes2[0], json_encode($fxJson, JSON_THROW_ON_ERROR)); fclose($pipes2[0]);
    $out2 = stream_get_contents($pipes2[1]); fclose($pipes2[1]); fclose($pipes2[2]);
    if (proc_close($proc2) !== 0) throw new RuntimeException('Cleanup failed: ' . $out2);
}

p4acheck($before === p4asnapshot($p) && $triggers === p4atriggers($p), 'Phase 5C fixtures restore exact test rows and trigger fingerprints');
echo "ALL PHASE 5C DUAL-BLIND REVIEW CHECKS PASSED\n";
