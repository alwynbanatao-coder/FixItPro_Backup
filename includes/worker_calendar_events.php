<?php
declare(strict_types=1);

function projectWorkerCalendarEvents(array $bookings, array $sessionSchedules, array $serviceNames, string $baseUrl): array
{
    $events = [];
    foreach ($bookings as $booking) {
        $bookingId = (int)($booking['id'] ?? 0);
        if ($bookingId < 1) {
            continue;
        }

        $sessions = is_array($sessionSchedules[$bookingId]['sessions'] ?? null)
            ? $sessionSchedules[$bookingId]['sessions']
            : [];
        $totalDays = max((int)($booking['total_days'] ?? 0), count($sessions));
        $isMultiDay = $totalDays > 1;
        $titles = array_values(array_filter(
            array_map('strval', $serviceNames[$bookingId] ?? []),
            static fn(string $title): bool => trim($title) !== ''
        ));
        $serviceTitle = $titles ? implode(', ', $titles) : (string)($booking['cat_name'] ?? 'Service booking');
        $customerName = (string)($booking['customer_name'] ?? 'Customer');
        $baseTitle = $serviceTitle . ' — ' . $customerName;

        if ($isMultiDay) {
            foreach ($sessions as $session) {
                $sessionStatus = (string)($session['status'] ?? '');
                if ($sessionStatus === 'cancelled') {
                    continue;
                }
                $sessionNumber = (int)($session['session_number'] ?? 0);
                $workDate = substr((string)($session['work_date'] ?? ''), 0, 10);
                $startTime = substr((string)($session['start_time'] ?? ''), 0, 8);
                $endTime = substr((string)($session['end_time'] ?? ''), 0, 8);
                if ($sessionNumber < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate)
                    || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $startTime)
                    || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $endTime)) {
                    continue;
                }

                if ($sessionStatus === 'pending') {
                    $sessionStatus = (string)($booking['status'] ?? '') === 'quotation_pending'
                        ? 'quotation_pending'
                        : 'pending';
                }
                $events[] = workerCalendarSessionEvent(
                    $booking,
                    $bookingId,
                    $sessionNumber,
                    $totalDays,
                    $workDate,
                    $startTime,
                    $endTime,
                    $sessionStatus,
                    $baseTitle,
                    $serviceTitle,
                    $customerName,
                    $baseUrl
                );
            }
            continue;
        }

        $startTimestamp = strtotime((string)($booking['scheduled_at'] ?? ''));
        if ($startTimestamp === false) {
            continue;
        }
        $durationMinutes = max(1, (int)($booking['duration_minutes'] ?? 120));
        $legacyTitle = (string)($booking['cat_name'] ?? 'Service booking') . ' — ' . $customerName;
        $legacyUrl = ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote'
            ? rtrim($baseUrl, '/') . '/quotation_requests.php?id=' . $bookingId
            : rtrim($baseUrl, '/') . '/worker/dashboard.php?booking_id=' . $bookingId . '#activeJobHandoffSection';
        $legacyColor = match ((string)($booking['status'] ?? '')) {
            'pending', 'quotation_pending' => '#EA580C',
            'completed' => '#10b981',
            'in_progress', 'arrived' => '#f59e0b',
            'accepted' => '#3b82f6',
            default => '#8b5cf6',
        };
        $events[] = [
            'id' => $bookingId,
            'bookingId' => $bookingId,
            'title' => $legacyTitle,
            'start' => date('Y-m-d\TH:i:s', $startTimestamp),
            'end' => date('Y-m-d\TH:i:s', $startTimestamp + ($durationMinutes * 60)),
            'color' => $legacyColor,
            'status' => (string)($booking['status'] ?? 'pending'),
            'statusLabel' => workerCalendarStatusLabel((string)($booking['status'] ?? 'pending')),
            'customerName' => $customerName,
            'barangay' => (string)($booking['service_barangay'] ?? ''),
            'url' => $legacyUrl,
        ];
    }

    return $events;
}

function workerCalendarSessionEvent(
    array $booking,
    int $bookingId,
    int $sessionNumber,
    int $totalDays,
    string $workDate,
    string $startTime,
    string $endTime,
    string $status,
    string $title,
    string $serviceTitle,
    string $customerName,
    string $baseUrl
): array {
    $status = in_array($status, ['quotation_pending', 'accepted', 'in_progress', 'completed'], true)
        ? $status
        : 'pending';

    return [
        'id' => $bookingId . '-session-' . $sessionNumber,
        'bookingId' => $bookingId,
        'title' => $title,
        'serviceTitle' => $serviceTitle,
        'start' => $workDate . 'T' . $startTime,
        'end' => $workDate . 'T' . $endTime,
        'color' => workerCalendarStatusColor($status),
        'status' => $status,
        'statusLabel' => workerCalendarStatusLabel($status),
        'sessionNumber' => $sessionNumber,
        'totalDays' => $totalDays,
        'dayLabel' => 'Day ' . $sessionNumber . ' of ' . $totalDays,
        'customerName' => $customerName,
        'barangay' => (string)($booking['service_barangay'] ?? ''),
        'url' => workerCalendarBookingUrl($booking, $bookingId, $status, $baseUrl),
    ];
}

function workerCalendarBookingUrl(array $booking, int $bookingId, string $status, string $baseUrl): string
{
    if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
        if ($status === 'quotation_pending' || $status === 'pending' || $status === 'completed') {
            return rtrim($baseUrl, '/') . '/quotation_requests.php?id=' . $bookingId;
        }
    }

    return rtrim($baseUrl, '/') . '/worker/dashboard.php?booking_id=' . $bookingId . '#activeJobHandoffSection';
}

function workerCalendarStatusLabel(string $status): string
{
    return match ($status) {
        'quotation_pending' => 'Quotation Pending',
        'accepted', 'arrived' => 'Accepted',
        'in_progress' => 'In Progress',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        default => 'Pending',
    };
}

function workerCalendarStatusColor(string $status): string
{
    return match ($status) {
        'pending', 'quotation_pending' => '#EA580C',
        'completed' => '#059669',
        'in_progress', 'arrived' => '#B45309',
        'accepted' => '#0284C7',
        default => '#64748B',
    };
}
