<?php

function bookingScheduleSchema(PDO $pdo): array
{
    static $schemaByConnection = [];
    $connectionId = spl_object_id($pdo);
    if (isset($schemaByConnection[$connectionId])) {
        return $schemaByConnection[$connectionId];
    }

    $schema = [
        'bookings' => [],
        'booking_work_sessions' => [],
        'booking_requested_work_sessions' => [],
    ];
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $tableExists = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
        foreach (array_keys($schema) as $table) {
            $tableExists->execute([$table]);
            if (!$tableExists->fetchColumn()) {
                continue;
            }
            foreach ($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC) as $column) {
                $schema[$table][$column['name']] = true;
            }
        }
    } else {
        $columns = $pdo->prepare("
            SELECT TABLE_NAME, COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN (?, ?, ?)
        ");
        $columns->execute(['bookings', 'booking_work_sessions', 'booking_requested_work_sessions']);
        foreach ($columns->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $schema[$column['TABLE_NAME']][$column['COLUMN_NAME']] = true;
        }
    }

    $schemaByConnection[$connectionId] = $schema;
    return $schema;
}

function fetchBookingSessionSchedules(PDO $pdo, array $bookingIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $bookingIds), static fn(int $id): bool => $id > 0)));
    if (!$ids) {
        return [];
    }

    $schema = bookingScheduleSchema($pdo);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $schedules = [];
    foreach ($ids as $id) {
        $schedules[$id] = ['total_days' => 0, 'total_minutes' => 0, 'sessions' => []];
    }

    $bookingColumns = ['id'];
    if (isset($schema['bookings']['total_days'])) {
        $bookingColumns[] = 'total_days';
    }
    if (isset($schema['bookings']['total_minutes'])) {
        $bookingColumns[] = 'total_minutes';
    }
    if (count($bookingColumns) > 1) {
        $bookingQuery = $pdo->prepare('SELECT ' . implode(',', $bookingColumns) . " FROM bookings WHERE id IN ({$placeholders})");
        $bookingQuery->execute($ids);
        foreach ($bookingQuery->fetchAll(PDO::FETCH_ASSOC) as $booking) {
            $id = (int)$booking['id'];
            if (isset($schedules[$id])) {
                $schedules[$id]['total_days'] = (int)($booking['total_days'] ?? 0);
                $schedules[$id]['total_minutes'] = (int)($booking['total_minutes'] ?? 0);
            }
        }
    }

    $workSessionIds = [];
    if (isset($schema['booking_work_sessions']['booking_id'])) {
        $sessionQuery = $pdo->prepare("
            SELECT booking_id, session_number, work_date, start_time, end_time, duration_minutes, status
            FROM booking_work_sessions
            WHERE booking_id IN ({$placeholders})
            ORDER BY booking_id ASC, session_number ASC
        ");
        $sessionQuery->execute($ids);
        foreach ($sessionQuery->fetchAll(PDO::FETCH_ASSOC) as $session) {
            $id = (int)$session['booking_id'];
            $schedules[$id]['sessions'][] = $session;
            $workSessionIds[$id] = true;
        }
    }

    $requestedIds = array_values(array_filter($ids, static fn(int $id): bool => !isset($workSessionIds[$id])));
    if ($requestedIds && isset($schema['booking_requested_work_sessions']['booking_id'])) {
        $requestedPlaceholders = implode(',', array_fill(0, count($requestedIds), '?'));
        $requestedQuery = $pdo->prepare("
            SELECT requested.booking_id, requested.session_number, requested.work_date,
                   requested.start_time, requested.end_time, requested.duration_minutes,
                   booking.status AS booking_status
            FROM booking_requested_work_sessions AS requested
            JOIN bookings AS booking ON booking.id = requested.booking_id
            WHERE requested.booking_id IN ({$requestedPlaceholders})
            ORDER BY requested.booking_id ASC, requested.session_number ASC
        ");
        $requestedQuery->execute($requestedIds);
        foreach ($requestedQuery->fetchAll(PDO::FETCH_ASSOC) as $session) {
            $id = (int)$session['booking_id'];
            $session['status'] = $session['booking_status'];
            $schedules[$id]['sessions'][] = $session;
        }
    }

    return $schedules;
}

function syncBookingWorkSessionStatus(PDO $pdo, int $bookingId, string $status): void
{
    if ($bookingId < 1 || !in_array($status, ['accepted', 'cancelled'], true)) {
        throw new InvalidArgumentException('Invalid booking session status update.');
    }

    $schema = bookingScheduleSchema($pdo);
    if (!isset($schema['booking_work_sessions']['booking_id'], $schema['booking_work_sessions']['status'])) {
        return;
    }

    if ($status === 'accepted') {
        $sql = "UPDATE booking_work_sessions SET status=? WHERE booking_id=? AND status='pending'";
    } else {
        $isMultiDay = false;
        if (isset($schema['bookings']['total_days'])) {
            $daysQuery = $pdo->prepare('SELECT total_days FROM bookings WHERE id=?');
            $daysQuery->execute([$bookingId]);
            $isMultiDay = (int)$daysQuery->fetchColumn() > 1;
        }
        $sql = $isMultiDay
            ? "UPDATE booking_work_sessions SET status=? WHERE booking_id=? AND status IN ('pending','accepted','in_progress')"
            : 'UPDATE booking_work_sessions SET status=? WHERE booking_id=?';
    }
    $update = $pdo->prepare($sql);
    $update->execute([$status, $bookingId]);
}

function renderBookingMultiDaySchedule(array $booking, array $scheduleData): string
{
    $scheduleBooking = $booking;
    $bookingSchedule = $scheduleData;
    ob_start();
    require __DIR__ . '/partials/multiday_schedule.php';
    return (string)ob_get_clean();
}
