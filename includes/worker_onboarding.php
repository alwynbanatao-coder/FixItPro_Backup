<?php
require_once __DIR__ . '/service_area.php';
function workerActiveServiceCount(PDO $pdo, int $workerProfileId): int {
    if ($workerProfileId <= 0) return 0;
    $q = $pdo->prepare('SELECT COUNT(*) FROM worker_services ws JOIN categories c ON c.id=ws.category_id WHERE ws.worker_id=? AND c.is_active=1');
    $q->execute([$workerProfileId]);
    $legacyCount = (int)$q->fetchColumn();
    $specificCount = 0;
    try {
        $sq = $pdo->prepare("SELECT COUNT(*) FROM worker_specific_services wss JOIN service_catalog s ON s.id=wss.service_id JOIN categories c ON c.id=s.category_id WHERE wss.worker_id=? AND wss.approval_status='approved' AND wss.is_active=1 AND s.is_active=1 AND c.is_active=1");
        $sq->execute([$workerProfileId]);
        $specificCount = (int)$sq->fetchColumn();
    } catch (Throwable $e) {
        $specificCount = 0;
    }
    return max($legacyCount, $specificCount);
}

/** Advisory summary only. Booking and availability guards remain authoritative. */
function workerOnboardingSummary(PDO $pdo,array $user,?array $profile): array {
    $id=(int)($profile['id']??0);
    $services=workerActiveServiceCount($pdo, $id);
    $q=$pdo->prepare('SELECT COUNT(*) FROM worker_schedule WHERE worker_id=? AND is_working=1 AND start_time<end_time');$q->execute([$id]);$days=(int)$q->fetchColumn();
    $q=$pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND status IN ('pending','approved')");$q->execute([$id]);$documents=(int)$q->fetchColumn();
    $q=$pdo->prepare("SELECT COUNT(*) FROM worker_certifications WHERE worker_id=? AND status='pending'");$q->execute([$id]);$pendingCerts=(int)$q->fetchColumn();
    // Saved public service pin only. Never fall back to home/device/travel GPS.
    $hasServicePin = $profile !== null && isWithinBacolodBoundary($profile['service_lat'] ?? null, $profile['service_lng'] ?? null);
    $items=[
        ['label'=>'Email verified','done'=>!empty($user['email_verified_at']),'url'=>'/resend-verification.php','detail'=>!empty($user['email_verified_at'])?'Your email address is verified.':'Verify your email to secure your account.'],
        ['label'=>'Worker profile','done'=>$profile!==null,'url'=>'/worker/profile.php','detail'=>'Review your contact details, rates and experience.'],
        ['label'=>'Saved public service location','done'=>$hasServicePin,'url'=>'/worker/profile.php#location-section','detail'=>$hasServicePin?'Your saved service pin is inside Bacolod City. This does not start live tracking.':'Save a valid public service pin inside Bacolod City so customers can discover your profile. This does not require continuous GPS tracking.'],
        ['label'=>'Services offered','done'=>$services>0,'url'=>'/worker/profile.php?specific_services=1','detail'=>$services.' active service(s) selected.'],
        ['label'=>'Working hours','done'=>$days>0,'url'=>'/worker/calendar.php','detail'=>$days.' working day(s) configured.'],
        ['label'=>'Identity documents','done'=>$documents>0,'url'=>'/worker/profile.php#identity-verification','detail'=>$documents>0?'Documents submitted; check their review status.':'Submit your identity document for review.'],
        ['label'=>'Administrator approval','done'=>(bool)$user['is_verified'],'url'=>'/worker/profile.php#identity-verification','detail'=>$user['is_verified']?'Your account is approved.':'Approval is pending. Review any rejection notes.'],
    ];
    return ['items'=>$items,'ready'=>(bool)$user['is_active']&&!empty($user['email_verified_at'])&&(bool)$user['is_verified']&&$profile!==null&&$hasServicePin&&$services>0&&$days>0,
        'pending_certifications'=>$pendingCerts];
}

/**
 * Evaluates worker eligibility to go online and returns a specific human-readable message if not eligible.
 * Returns null if the worker meets all requirements to go online.
 */
function workerOnlineEligibilityNotice(PDO $pdo, array $user, ?array $profile): ?string {
    if (empty($user['email_verified_at'])) {
        return 'Please verify your email before going online.';
    }

    if (empty($user['is_verified'])) {
        $profileId = (int)($profile['id'] ?? 0);
        $status = null;
        if ($profileId > 0) {
            $stmt = $pdo->prepare("SELECT status FROM worker_verifications WHERE worker_id=? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$profileId]);
            $status = $stmt->fetchColumn();
        }
        if ($status === 'pending') {
            return 'Your identity verification is awaiting administrator approval.';
        } elseif ($status === 'rejected') {
            return 'Your identity verification was rejected. Please resubmit your identity documents for administrator review.';
        }
        return 'Please submit your identity verification documents and wait for administrator approval before going online.';
    }

    if (!$profile) {
        return 'Please complete your worker profile before going online.';
    }

    $profileId = (int)$profile['id'];

    $hasServicePin = isWithinBacolodBoundary($profile['service_lat'] ?? null, $profile['service_lng'] ?? null);
    if (!$hasServicePin) {
        return 'Please save your service location within Bacolod City before going online.';
    }

    if (workerActiveServiceCount($pdo, $profileId) === 0) {
        return 'Please select at least one service offered before going online.';
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM worker_schedule WHERE worker_id=? AND is_working=1 AND start_time<end_time');
    $stmt->execute([$profileId]);
    if ((int)$stmt->fetchColumn() === 0) {
        return 'Please configure your weekly working hours before going online.';
    }

    return null;
}
