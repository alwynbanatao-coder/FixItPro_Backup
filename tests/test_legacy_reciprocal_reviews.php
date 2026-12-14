<?php
declare(strict_types=1);
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/booking_reviews.php';

$pdo = getDB();
$checks = 0;
function reciprocalCheck(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    ++$checks;
    echo "PASS: {$label}\n";
}

$tag = bin2hex(random_bytes(8));
$customerId = 0;
$workerId = 0;
$bookingId = 0;
try {
    foreach (['customer', 'worker'] as $role) {
        $pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')
            ->execute(['Reciprocal Review Test', "reciprocal-{$tag}-{$role}@example.test", password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), $role]);
        if ($role === 'customer') $customerId = (int)$pdo->lastInsertId();
        else $workerId = (int)$pdo->lastInsertId();
    }
    $pdo->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours) VALUES (?,350,1)')->execute([$workerId]);
    $categoryId = (int)$pdo->query('SELECT id FROM categories WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
    if ($categoryId <= 0) throw new RuntimeException('Active service category required.');
    $pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,status,address,hourly_rate_snapshot,minimum_billable_hours_snapshot,estimated_duration_hours,estimated_labor_cost,pricing_method,total_price,duration_hours,booking_model) VALUES (?,?,?,NOW(),'completed','Synthetic review destination',350,1,1,350,'hourly',350,1,'legacy_hourly')")
        ->execute([$customerId, $workerId, $categoryId]);
    $bookingId = (int)$pdo->lastInsertId();

    reciprocalCheck(submitLegacyWorkerReview($pdo, $workerId, $bookingId, ['rating'=>'5','comment'=>'Reliable customer.']), 'worker can review customer on completed legacy booking');
    reciprocalCheck(!submitLegacyWorkerReview($pdo, $workerId, $bookingId, ['rating'=>'3','comment'=>'Duplicate']), 'worker review retry reuses the existing review');
    reciprocalCheck(submitBookingReview($pdo, $customerId, $bookingId, [
        'punctuality_rating'=>'5','quality_rating'=>'4','communication_rating'=>'3','comment'=>'Completed service review'
    ]), 'worker review does not block customer review');

    $q = $pdo->prepare('SELECT reviewer_role,rating,is_published FROM reviews WHERE booking_id=? ORDER BY reviewer_role');
    $q->execute([$bookingId]);
    $reviews = $q->fetchAll(PDO::FETCH_ASSOC);
    reciprocalCheck(count($reviews) === 2 && $reviews[0]['reviewer_role'] === 'customer' && $reviews[1]['reviewer_role'] === 'worker', 'legacy booking stores one review from each participant');
    $q = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND dedupe_key=?');
    $q->execute([$customerId, 'booking:' . $bookingId . ':worker_review:' . $workerId]);
    reciprocalCheck((int)$q->fetchColumn() === 1, 'customer receives one worker-review notification');
    reciprocalCheck((float)$pdo->query('SELECT avg_rating FROM worker_profiles WHERE user_id=' . $workerId)->fetchColumn() === 4.0, 'worker review does not affect the public worker rating');
} finally {
    if ($bookingId > 0) {
        $pdo->prepare('DELETE FROM reviews WHERE booking_id=?')->execute([$bookingId]);
        $pdo->prepare('DELETE FROM booking_status_history WHERE booking_id=?')->execute([$bookingId]);
        $pdo->prepare('DELETE FROM bookings WHERE id=?')->execute([$bookingId]);
    }
    foreach ([$customerId, $workerId] as $userId) {
        if ($userId <= 0) continue;
        $pdo->prepare('DELETE FROM notifications WHERE user_id=?')->execute([$userId]);
        if ($userId === $workerId) $pdo->prepare('DELETE FROM worker_profiles WHERE user_id=?')->execute([$userId]);
        $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$userId]);
    }
}

echo "All {$checks} legacy reciprocal review checks passed.\n";
