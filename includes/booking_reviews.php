<?php
require_once __DIR__.'/booking_model.php';
require_once __DIR__ . '/numeric_validation.php';
require_once __DIR__ . '/classes/SpecificQuoteReviewService.php';

/** Persist one completed-booking review, rating cache and notification together. */
function submitBookingReview(PDO $pdo, int $customerId, int $bookingId, array $input): bool {
    $scores=[];
    foreach (['punctuality_rating','quality_rating','communication_rating'] as $field) {
        $scores[]=validatedInteger($input[$field] ?? null, 'Each review score', 1, 5);
    }
    $comment=$input['comment'] ?? '';
    if (!is_string($comment)) throw new InvalidArgumentException('Please provide a valid review comment.');
    $comment=trim($comment);
    if ($pdo->inTransaction()) throw new LogicException('Review submission requires its own transaction.');
    // Lookup outside the transaction so a lock wait cannot pin an old rating snapshot.
    // Assignment and ownership are revalidated using the locked booking below.
    $lookup=$pdo->prepare('SELECT worker_id FROM bookings WHERE id=? AND customer_id=?');
    $lookup->execute([$bookingId,$customerId]);$workerId=(int)$lookup->fetchColumn();
    if (!$workerId) throw new DomainException('Booking not found or not eligible for review.');
    $pdo->beginTransaction();
    try {
        // Match booking lifecycle lock order and serialize rating-cache updates.
        $profile=$pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
        $profile->execute([$workerId]);
        if (!$profile->fetchColumn()) throw new DomainException('Booking not found or not eligible for review.');
        $booking=$pdo->prepare('SELECT worker_id,customer_id,status,booking_model FROM bookings WHERE id=? FOR UPDATE');
        $booking->execute([$bookingId]);$current=$booking->fetch();
        if($current)assertLegacyBookingModel($current);
        if (!$current || (int)$current['customer_id']!==$customerId || (int)$current['worker_id']!==$workerId || $current['status']!=='completed') throw new DomainException('Booking not found or not eligible for review.');
        $actor=$pdo->prepare("SELECT name FROM users WHERE id=? AND role='customer' AND is_active=1 LOCK IN SHARE MODE");
        $actor->execute([$customerId]);$name=$actor->fetchColumn();
        if ($name===false) throw new DomainException('An active customer account is required to submit a review.');
        $reviewRoleReady = SpecificQuoteReviewService::schemaReady($pdo);
        $existing=$pdo->prepare('SELECT id FROM reviews WHERE booking_id=?' . ($reviewRoleReady ? " AND reviewer_role='customer'" : '') . ' FOR UPDATE');
        $existing->execute([$bookingId]);
        if ($existing->fetchColumn()) { $pdo->commit(); return false; }
        $rating=(int)round(array_sum($scores)/3);
        if ($reviewRoleReady) {
            $pdo->prepare("INSERT INTO reviews (booking_id,customer_id,worker_id,reviewer_role,rating,punctuality_rating,quality_rating,communication_rating,comment) VALUES (?,?,?,'customer',?,?,?,?,?)")
                ->execute([$bookingId,$customerId,$workerId,$rating,...$scores,$comment]);
        } else {
            $pdo->prepare('INSERT INTO reviews (booking_id,customer_id,worker_id,rating,punctuality_rating,quality_rating,communication_rating,comment) VALUES (?,?,?,?,?,?,?,?)')->execute([$bookingId,$customerId,$workerId,$rating,...$scores,$comment]);
        }
        SpecificQuoteReviewService::recalculateWorkerAvgRating($pdo, $workerId);
        $message=$name.' rated your service '.$rating.'/5 stars.' . ($comment ? ' — "'.mb_substr($comment,0,80).(mb_strlen($comment)>80?'…':'').'"' : '');
        $pdo->prepare("INSERT INTO notifications (user_id,title,message,type,dedupe_key) VALUES (?,'New Review Received',?,'review',?) ON DUPLICATE KEY UPDATE id=id")->execute([$workerId,$message,'booking:'.$bookingId.':customer_review:'.$workerId]);
        $pdo->commit();return true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

/** Persist a worker's reciprocal review for a completed legacy booking. */
function submitLegacyWorkerReview(PDO $pdo, int $workerId, int $bookingId, array $input): bool {
    if (!SpecificQuoteReviewService::schemaReady($pdo)) {
        throw new DomainException('Reciprocal reviews are unavailable until the review upgrade is installed.');
    }
    $rating = validatedInteger($input['rating'] ?? null, 'Review rating', 1, 5);
    $comment = $input['comment'] ?? '';
    if (!is_string($comment)) throw new InvalidArgumentException('Please provide valid review feedback.');
    $comment = trim($comment);
    if (mb_strlen($comment) > 2000) throw new InvalidArgumentException('Review feedback must be 2000 characters or fewer.');
    if ($pdo->inTransaction()) throw new LogicException('Review submission requires its own transaction.');

    $lookup = $pdo->prepare("SELECT customer_id FROM bookings WHERE id=? AND worker_id=? AND status='completed' AND booking_model='legacy_hourly'");
    $lookup->execute([$bookingId, $workerId]);
    $customerId = (int)$lookup->fetchColumn();
    if ($customerId <= 0) throw new DomainException('Booking not found or not eligible for review.');

    $pdo->beginTransaction();
    try {
        $profile = $pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
        $profile->execute([$workerId]);
        if (!$profile->fetchColumn()) throw new DomainException('An active worker profile is required to submit a review.');
        $booking = $pdo->prepare('SELECT customer_id,worker_id,status,booking_model FROM bookings WHERE id=? FOR UPDATE');
        $booking->execute([$bookingId]);
        $current = $booking->fetch(PDO::FETCH_ASSOC);
        if ($current) assertLegacyBookingModel($current);
        if (!$current || (int)$current['worker_id'] !== $workerId || (int)$current['customer_id'] !== $customerId || $current['status'] !== 'completed') {
            throw new DomainException('Booking not found or not eligible for review.');
        }
        $actor = $pdo->prepare("SELECT name FROM users WHERE id=? AND role='worker' AND is_active=1 LOCK IN SHARE MODE");
        $actor->execute([$workerId]);
        $workerName = $actor->fetchColumn();
        if ($workerName === false) throw new DomainException('An active worker account is required to submit a review.');
        $existing = $pdo->prepare("SELECT id FROM reviews WHERE booking_id=? AND reviewer_role='worker' FOR UPDATE");
        $existing->execute([$bookingId]);
        if ($existing->fetchColumn()) { $pdo->commit(); return false; }

        $pdo->prepare("INSERT INTO reviews (booking_id,customer_id,worker_id,reviewer_role,rating,comment,is_hidden,is_published,published_at) VALUES (?,?,?,'worker',?,?,0,1,NOW())")
            ->execute([$bookingId,$customerId,$workerId,$rating,$comment !== '' ? $comment : null]);
        $message = $workerName . ' shared a review about your completed service.';
        $pdo->prepare("INSERT INTO notifications (user_id,title,message,type,dedupe_key) VALUES (?,'Worker Review Received',?,'review',?) ON DUPLICATE KEY UPDATE id=id")
            ->execute([$customerId,$message,'booking:'.$bookingId.':worker_review:'.$workerId]);
        $pdo->commit();
        return true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}
