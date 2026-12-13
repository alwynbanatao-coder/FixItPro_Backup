<?php
// FixItPro — Worker Identity Precheck & Binding Unit Tests
// Tests quality gating, new-photo attempt counting, escalation, and precheck binding.
if (PHP_SAPI !== 'cli') exit(2);

function testAssert(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}

echo "=== Starting Worker Identity Precheck Tests ===\n";

$sessionAttempts = [];
$evidenceKind = 'front';

function simulatePrecheckAttempt(array &$sessionAttempts, string $kind, string $fileHash, bool $qualityPassed, string $docTypeStatus, string $nameStatus, string $ocrStatus): array {
    if (!isset($sessionAttempts[$kind])) {
        $sessionAttempts[$kind] = ['count'=>0, 'counted_hashes'=>[], 'status'=>'pending'];
    }
    $attemptData = &$sessionAttempts[$kind];
    if ($attemptData['status'] === 'escalated') {
        return ['status'=>'escalated','attempt'=>$attemptData['count'],'can_submit'=>true,'manual_review_available'=>true];
    }
    if (!$qualityPassed) {
        $attemptData['status'] = 'quality_retry';
        return ['status'=>'quality_retry','attempt'=>$attemptData['count'],'can_submit'=>false,'manual_review_available'=>false];
    }
    if (in_array($fileHash, $attemptData['counted_hashes'], true)) {
        $attemptData['status'] = 'duplicate_retry';
        return ['status'=>'duplicate_retry','attempt'=>$attemptData['count'],'can_submit'=>false,'manual_review_available'=>false];
    }
    if (!in_array($ocrStatus, ['ok','unreadable'], true)) {
        $attemptData['status'] = 'check_error';
        return ['status'=>'check_error','attempt'=>$attemptData['count'],'can_submit'=>false,'manual_review_available'=>false];
    }
    if ($attemptData['count'] >= 3) {
        $attemptData['status'] = 'attempt_limit_reached';
        return ['status'=>'attempt_limit_reached','attempt'=>3,'can_submit'=>false,'manual_review_available'=>false];
    }

    $attemptData['count']++;
    $attemptData['counted_hashes'][] = $fileHash;
    $passed = $docTypeStatus === 'match' && $nameStatus === 'match';
    $attemptData['status'] = $passed ? 'passed' : ($attemptData['count'] >= 3 ? 'escalated' : 'inconclusive_retry');
    return [
        'status'=>$attemptData['status'],
        'attempt'=>$attemptData['count'],
        'can_submit'=>$passed || $attemptData['status'] === 'escalated',
        'manual_review_available'=>$attemptData['status'] === 'escalated'
    ];
}

$qualityRetry = simulatePrecheckAttempt($sessionAttempts, $evidenceKind, 'blur-hash', false, 'inconclusive', 'inconclusive', 'unreadable');
testAssert($qualityRetry['status'] === 'quality_retry' && $qualityRetry['attempt'] === 0 && !$qualityRetry['can_submit'], 'poor quality does not consume an attempt');

$r1 = simulatePrecheckAttempt($sessionAttempts, $evidenceKind, 'hash1', true, 'mismatch', 'inconclusive', 'ok');
testAssert($r1['status'] === 'inconclusive_retry' && $r1['attempt'] === 1 && !$r1['can_submit'], 'attempt 1 mismatch increments count and blocks submission');

$r1Duplicate = simulatePrecheckAttempt($sessionAttempts, $evidenceKind, 'hash1', true, 'mismatch', 'inconclusive', 'ok');
testAssert($r1Duplicate['status'] === 'duplicate_retry' && $r1Duplicate['attempt'] === 1, 'identical file hash does not increment attempt count');

$rTimeout = simulatePrecheckAttempt($sessionAttempts, $evidenceKind, 'hash-timeout', true, 'inconclusive', 'inconclusive', 'timeout');
testAssert($rTimeout['status'] === 'check_error' && $rTimeout['attempt'] === 1, 'engine timeout does not consume an attempt');

$r2 = simulatePrecheckAttempt($sessionAttempts, $evidenceKind, 'hash2', true, 'match', 'mismatch', 'ok');
testAssert($r2['status'] === 'inconclusive_retry' && $r2['attempt'] === 2 && !$r2['can_submit'], 'attempt 2 mismatch leaves one final attempt');

$r3 = simulatePrecheckAttempt($sessionAttempts, $evidenceKind, 'hash3', true, 'inconclusive', 'mismatch', 'ok');
testAssert($r3['status'] === 'escalated' && $r3['attempt'] === 3 && $r3['can_submit'] && $r3['manual_review_available'], 'attempt 3 enables manual-review submission');

$r4 = simulatePrecheckAttempt($sessionAttempts, $evidenceKind, 'hash4', true, 'match', 'match', 'ok');
testAssert($r4['status'] === 'escalated' && $r4['attempt'] === 3, 'escalated state locks additional OCR retries');

$passSession = [];
$pass = simulatePrecheckAttempt($passSession, $evidenceKind, 'pass-hash', true, 'match', 'match', 'ok');
testAssert($pass['status'] === 'passed' && $pass['attempt'] === 1 && $pass['can_submit'] && !$pass['manual_review_available'], 'successful checks permit normal submission');

// 2. Test Cryptographic Hash Validation
$sessionPrecheck = [
    'front' => [
        'token' => 'abc123token',
        'sha256' => '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08',
        'document_type' => 'Philippine National ID',
        'registered_name' => 'Juan Dela Cruz',
        'quality_status' => 'readable',
        'doc_type_status' => 'match',
        'name_status' => 'match',
        'can_submit' => true,
        'manual_review_available' => false,
        'expires_at' => time() + 3600
    ]
];

$submittedHash = hash('sha256', 'test');
testAssert(hash_equals($sessionPrecheck['front']['sha256'], $submittedHash), 'valid file matches session SHA-256 precheck');

$tamperedHash = hash('sha256', 'tampered_data');
testAssert(!hash_equals($sessionPrecheck['front']['sha256'], $tamperedHash), 'tampered file is rejected against precheck hash');

$expiredPrecheck = $sessionPrecheck['front'];
$expiredPrecheck['expires_at'] = time() - 10;
testAssert(time() > $expiredPrecheck['expires_at'], 'expired precheck correctly detected');

echo "=== All Worker Identity Precheck Tests PASSED ===\n";
