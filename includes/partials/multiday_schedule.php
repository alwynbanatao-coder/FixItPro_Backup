<?php
$scheduleBookingData = is_array($scheduleBooking ?? null) ? $scheduleBooking : [];
$scheduleData = is_array($bookingSchedule ?? null) ? $bookingSchedule : [];
$scheduleSessions = is_array($scheduleData['sessions'] ?? null) ? $scheduleData['sessions'] : [];
$scheduleDayCount = max((int)($scheduleData['total_days'] ?? $scheduleBookingData['total_days'] ?? 0), count($scheduleSessions));
if ($scheduleDayCount <= 1 && !$scheduleSessions) {
    return;
}

$scheduleMinutes = (int)($scheduleData['total_minutes'] ?? 0);
$scheduleCompletedDays = count(array_filter(
    $scheduleSessions,
    static fn(array $session): bool => (string)($session['status'] ?? '') === 'completed'
));
if ($scheduleMinutes <= 0) {
    foreach ($scheduleSessions as $scheduleSession) {
        $scheduleMinutes += max(0, (int)($scheduleSession['duration_minutes'] ?? 0));
    }
}
if ($scheduleMinutes <= 0) {
    $scheduleMinutes = max(0, (int)($scheduleBookingData['total_minutes'] ?? 0));
}

$scheduleTimeLabel = static function ($time): ?string {
    $time = trim((string)$time);
    if ($time === '') {
        return null;
    }
    $format = strlen($time) === 5 ? '!H:i' : '!H:i:s';
    $parsed = DateTimeImmutable::createFromFormat($format, $time, new DateTimeZone('Asia/Manila'));
    return $parsed ? $parsed->format('g:i A') : null;
};
$scheduleDateLabel = static function ($date): ?string {
    $date = substr(trim((string)$date), 0, 10);
    if ($date === '') {
        return null;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Asia/Manila'));
    return $parsed && $parsed->format('Y-m-d') === $date ? $parsed->format('D, M j, Y') : null;
};
$scheduleStatus = static function ($status): array {
    $status = match ((string)$status) {
        'arrived', 'reschedule_requested' => 'accepted',
        'quotation_pending', 'pending' => 'pending',
        'ended_early' => 'completed',
        'declined', 'expired', 'unavailable_conflict' => 'cancelled',
        default => (string)$status,
    };
    return match ($status) {
        'accepted' => ['Accepted', 'accepted'],
        'in_progress' => ['In Progress', 'in-progress'],
        'completed' => ['Completed', 'completed'],
        'cancelled' => ['Cancelled', 'cancelled'],
        default => ['Pending', 'pending'],
    };
};
$firstDate = $scheduleSessions ? $scheduleDateLabel($scheduleSessions[0]['work_date'] ?? null) : null;
$lastSession = $scheduleSessions ? $scheduleSessions[count($scheduleSessions) - 1] : [];
$lastDate = $scheduleDateLabel($lastSession['work_date'] ?? null);
$scheduleDateSpan = $firstDate && $lastDate ? $firstDate . ' – ' . $lastDate : 'Dates unavailable';
?>
<section class="booking-schedule-breakdown" aria-label="Multi-day schedule breakdown">
  <div class="booking-schedule-breakdown__header">
    <h3>Multi-Day Schedule Breakdown</h3>
    <span class="booking-schedule-summary" aria-label="Multi-Day Project schedule summary"><?= $scheduleDayCount ?>-Day Project · <?= e($scheduleDateSpan) ?> · <?= number_format($scheduleMinutes / 60, 1) ?> Total Hours</span>
    <?php if ($scheduleDayCount > 1): ?><span class="booking-schedule-progress">Completed <?= $scheduleCompletedDays ?> of <?= $scheduleDayCount ?> Days</span><?php endif; ?>
  </div>
  <?php if ($scheduleSessions): ?>
    <div class="booking-schedule-table-wrap">
      <table class="booking-schedule-table">
        <caption class="sr-only">Scheduled work dates, shift windows, durations, and session statuses</caption>
        <thead>
          <tr><th scope="col">Session</th><th scope="col">Date</th><th scope="col">Shift</th><th scope="col">Duration</th><th scope="col">Status</th></tr>
        </thead>
        <tbody>
          <?php foreach ($scheduleSessions as $scheduleIndex => $scheduleSession):
            $workDate = (string)($scheduleSession['work_date'] ?? '');
            $dateLabel = $scheduleDateLabel($workDate);
            $startLabel = $scheduleTimeLabel($scheduleSession['start_time'] ?? null);
            $endLabel = $scheduleTimeLabel($scheduleSession['end_time'] ?? null);
            $durationMinutes = $scheduleSession['duration_minutes'] ?? null;
            [$statusLabel, $statusClass] = $scheduleStatus($scheduleSession['status'] ?? $scheduleSession['booking_status'] ?? '');
          ?>
          <tr>
            <th scope="row">Day <?= (int)($scheduleSession['session_number'] ?? ($scheduleIndex + 1)) ?></th>
            <td><time datetime="<?= e($workDate) ?>"><?= e($dateLabel ?? ($workDate !== '' ? $workDate : 'Date unavailable')) ?></time></td>
            <td><?= $startLabel !== null && $endLabel !== null ? e($startLabel . ' – ' . $endLabel) : 'Time unavailable' ?></td>
            <td class="booking-schedule-duration"><?= is_numeric($durationMinutes) ? number_format((int)$durationMinutes / 60, 1) . ' hrs' : 'Duration unavailable' ?></td>
            <td><span class="booking-schedule-status booking-schedule-status--<?= e($statusClass) ?>"><?= e($statusLabel) ?></span></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if (count($scheduleSessions) < $scheduleDayCount): ?>
      <p class="booking-schedule-unavailable" role="status">Some scheduled session details are not available yet.</p>
    <?php endif; ?>
  <?php else: ?>
    <p class="booking-schedule-unavailable" role="status">Scheduled session details are not available yet.</p>
  <?php endif; ?>
</section>
