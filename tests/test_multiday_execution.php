<?php

require_once __DIR__ . '/../includes/classes/MultiDayBookingSessionService.php';

function assertMultiDayExecution(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

function expectSessionOrderRejection(callable $operation): void
{
    try {
        $operation();
    } catch (DomainException $exception) {
        assertMultiDayExecution(
            strpos($exception->getMessage(), 'previous days') !== false,
            'Out-of-order session rejection should explain that previous days must be completed.'
        );
        return;
    }
    assertMultiDayExecution(false, 'Out-of-order session operation was not rejected.');
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE bookings (
    id INTEGER PRIMARY KEY,
    worker_id INTEGER NOT NULL,
    customer_id INTEGER NOT NULL,
    booking_model TEXT NOT NULL,
    status TEXT NOT NULL,
    total_days INTEGER NOT NULL,
    total_minutes INTEGER NOT NULL,
    accepted_quotation_id INTEGER,
    completed_at TEXT,
    updated_at TEXT
)");
$pdo->exec("CREATE TABLE booking_work_sessions (
    id INTEGER PRIMARY KEY,
    booking_id INTEGER NOT NULL,
    worker_id INTEGER NOT NULL,
    session_number INTEGER NOT NULL,
    work_date TEXT NOT NULL,
    start_time TEXT NOT NULL,
    end_time TEXT NOT NULL,
    duration_minutes INTEGER NOT NULL,
    status TEXT NOT NULL,
    worker_notes TEXT,
    updated_at TEXT,
    UNIQUE (booking_id, session_number)
)");
$pdo->exec('CREATE TABLE booking_requested_work_sessions (id INTEGER PRIMARY KEY, booking_id INTEGER)');
$pdo->exec('CREATE TABLE booking_requested_services (booking_id INTEGER NOT NULL, service_id INTEGER NOT NULL, progress_status TEXT NOT NULL, completed_at TEXT)');
$pdo->exec('CREATE TABLE booking_quotation_services (booking_id INTEGER NOT NULL, service_id INTEGER NOT NULL, quotation_id INTEGER NOT NULL)');
$pdo->exec("CREATE TABLE booking_status_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    booking_id INTEGER NOT NULL,
    from_status TEXT,
    to_status TEXT NOT NULL,
    changed_by INTEGER NOT NULL,
    actor_role TEXT NOT NULL,
    reason TEXT NOT NULL
)");
$pdo->exec("CREATE TABLE notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    message TEXT NOT NULL,
    type TEXT NOT NULL,
    dedupe_key TEXT NOT NULL UNIQUE
)");

$insertBooking = $pdo->prepare("INSERT INTO bookings
    (id,worker_id,customer_id,booking_model,status,total_days,total_minutes,accepted_quotation_id)
    VALUES (?,77,99,'specific_quote',?,3,1080,100)");
$insertBooking->execute([1, 'accepted']);
$insertSession = $pdo->prepare("INSERT INTO booking_work_sessions
    (id,booking_id,worker_id,session_number,work_date,start_time,end_time,duration_minutes,status)
    VALUES (?,?,77,?,'2026-12-15','08:00:00','14:00:00',360,?)");
for ($day = 1; $day <= 3; $day++) {
    $insertSession->execute([$day, 1, $day, 'accepted']);
}
$pdo->exec("INSERT INTO booking_requested_services VALUES (1,501,'in_progress',NULL)");
$pdo->exec("INSERT INTO booking_quotation_services VALUES (1,501,100)");

$service = new MultiDayBookingSessionService($pdo, 77, 'worker');
expectSessionOrderRejection(static function () use ($service): void {
    $service->startSession(1, 2);
});

$pdo->prepare("UPDATE booking_work_sessions SET status='in_progress' WHERE booking_id=1 AND session_number=3")->execute();
expectSessionOrderRejection(static function () use ($service): void {
    $service->completeSession(1, 3);
});
$pdo->prepare("UPDATE booking_work_sessions SET status='accepted' WHERE booking_id=1 AND session_number=3")->execute();

$service->startSession(1, 1);
assertMultiDayExecution(
    $pdo->query('SELECT status FROM bookings WHERE id=1')->fetchColumn() === 'in_progress',
    'Starting Day 1 should move the parent booking into progress.'
);
$service->completeSession(1, 1, '<b>Finished first day</b>');
$dayOne = $pdo->query('SELECT status,worker_notes FROM booking_work_sessions WHERE booking_id=1 AND session_number=1')->fetch(PDO::FETCH_ASSOC);
assertMultiDayExecution($dayOne['status'] === 'completed', 'Day 1 should be marked completed.');
assertMultiDayExecution($dayOne['worker_notes'] === 'Finished first day', 'Worker notes should be sanitized before saving.');
assertMultiDayExecution(
    $pdo->query('SELECT status FROM bookings WHERE id=1')->fetchColumn() === 'in_progress',
    'Completing Day 1 of 3 must leave the parent booking in progress.'
);
assertMultiDayExecution(
    $pdo->query("SELECT message FROM notifications WHERE dedupe_key='multiday-session:1:1:completed'")->fetchColumn() === 'Booking #1: Day 1 of 3 completed.',
    'Completing a non-final day should notify the customer.'
);

$service->startSession(1, 2);
$service->completeSession(1, 2);
$service->startSession(1, 3);
$service->completeSession(1, 3);
$completedBooking = $pdo->query('SELECT status,completed_at FROM bookings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
assertMultiDayExecution($completedBooking['status'] === 'completed', 'Completing the final session should complete the parent booking.');
assertMultiDayExecution(!empty($completedBooking['completed_at']), 'Final session completion should set completed_at.');
assertMultiDayExecution(
    $pdo->query('SELECT progress_status FROM booking_requested_services WHERE booking_id=1 AND service_id=501')->fetchColumn() === 'completed',
    'Final project rollup should mark the accepted quotation service complete for settlement.'
);
assertMultiDayExecution(
    (int)$pdo->query("SELECT COUNT(*) FROM booking_status_history WHERE booking_id=1 AND to_status='completed'")->fetchColumn() === 1,
    'Final parent completion should be recorded in booking status history.'
);
assertMultiDayExecution(
    $pdo->query("SELECT type FROM notifications WHERE dedupe_key='multiday-booking:1:completed'")->fetchColumn() === 'review',
    'Final completion should send the customer a review/settlement notification.'
);

$insertBooking->execute([2, 'in_progress']);
$insertSession->execute([4, 2, 1, 'completed']);
$insertSession->execute([5, 2, 2, 'accepted']);
$insertSession->execute([6, 2, 3, 'pending']);
syncBookingWorkSessionStatus($pdo, 2, 'cancelled');
$cancelledStatuses = $pdo->query('SELECT status FROM booking_work_sessions WHERE booking_id=2 ORDER BY session_number')->fetchAll(PDO::FETCH_COLUMN);
assertMultiDayExecution(
    $cancelledStatuses === ['completed', 'cancelled', 'cancelled'],
    'Multi-day cancellation should preserve completed sessions and cancel only unfinished sessions.'
);

$pdo->prepare("INSERT INTO bookings (id,worker_id,customer_id,booking_model,status,total_days,total_minutes)
    VALUES (3,77,99,'specific_quote','in_progress',1,60)")->execute();
$pdo->prepare("INSERT INTO booking_work_sessions
    (id,booking_id,worker_id,session_number,work_date,start_time,end_time,duration_minutes,status)
    VALUES (7,3,77,1,'2026-12-15','08:00:00','09:00:00',60,'completed')")->execute();
syncBookingWorkSessionStatus($pdo, 3, 'cancelled');
assertMultiDayExecution(
    $pdo->query('SELECT status FROM booking_work_sessions WHERE booking_id=3')->fetchColumn() === 'cancelled',
    'Single-day cancellation behavior should remain unchanged.'
);

echo "PASS: sequential multi-day execution, parent rollup, notifications, and cancellation preservation.\n";
