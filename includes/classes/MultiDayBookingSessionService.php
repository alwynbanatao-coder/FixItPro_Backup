<?php
declare(strict_types=1);

require_once __DIR__ . '/../booking_schedule.php';
require_once __DIR__ . '/BookingCancellation.php';

final class MultiDayBookingSessionService
{
    private PDO $pdo;
    private int $userId;
    private string $role;

    public function __construct(PDO $pdo, int $userId, string $role)
    {
        $this->pdo = $pdo;
        $this->userId = $userId;
        $this->role = $role;
    }

    private function atomically(callable $operation)
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT multiday_booking_session');
        }
        try {
            $result = $operation();
            if ($ownsTransaction) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT multiday_booking_session');
            }
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT multiday_booking_session');
                $this->pdo->exec('RELEASE SAVEPOINT multiday_booking_session');
            }
            throw $exception;
        }
    }

    private function lockBooking(int $bookingId): array
    {
        $workerRole = defined('ROLE_WORKER') ? ROLE_WORKER : 'worker';
        if ($this->role !== $workerRole) {
            throw new DomainException('Only the assigned worker may manage daily sessions.', 403);
        }
        $lockClause = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $query = $this->pdo->prepare('SELECT * FROM bookings WHERE id=?' . $lockClause);
        $query->execute([$bookingId]);
        $booking = $query->fetch(PDO::FETCH_ASSOC);
        if (!$booking || (int)($booking['worker_id'] ?? 0) !== $this->userId) {
            throw new DomainException('Booking not found or access denied.', 403);
        }
        if (($booking['booking_model'] ?? '') !== 'specific_quote' || (int)($booking['total_days'] ?? 0) <= 1) {
            throw new DomainException('Daily session actions are only available for multi-day bookings.', 409);
        }
        return $booking;
    }

    private function lockedSessions(int $bookingId): array
    {
        $schema = bookingScheduleSchema($this->pdo);
        foreach (['booking_id', 'worker_id', 'session_number', 'status', 'worker_notes'] as $requiredColumn) {
            if (!isset($schema['booking_work_sessions'][$requiredColumn])) {
                throw new DomainException('Multi-day session execution is unavailable on this database schema.', 409);
            }
        }
        $lockClause = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $query = $this->pdo->prepare('SELECT * FROM booking_work_sessions WHERE booking_id=? ORDER BY session_number ASC' . $lockClause);
        $query->execute([$bookingId]);
        $sessions = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $session) {
            $sessions[(int)$session['session_number']] = $session;
        }
        return $sessions;
    }

    private function assertSequential(array $sessions, int $sessionNumber): void
    {
        if (!isset($sessions[$sessionNumber])) {
            throw new DomainException('The requested daily session was not found.', 404);
        }
        for ($number = 1; $number < $sessionNumber; $number++) {
            if (!isset($sessions[$number]) || ($sessions[$number]['status'] ?? '') !== 'completed') {
                throw new DomainException('Complete all previous days before starting or completing this session.', 409);
            }
        }
    }

    private function recordStatusHistory(array $booking, string $toStatus, string $reason): void
    {
        $this->pdo->prepare('INSERT INTO booking_status_history (booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,?,?,?,?,?)')
            ->execute([(int)$booking['id'], (string)$booking['status'], $toStatus, $this->userId, $this->role, $reason]);
    }

    private function notifyCustomer(int $customerId, string $title, string $message, string $dedupeKey, string $type = 'booking'): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $sql = 'INSERT INTO notifications (user_id,title,message,type,dedupe_key) VALUES (?,?,?,?,?) ON CONFLICT(dedupe_key) DO NOTHING';
        } else {
            $sql = 'INSERT INTO notifications (user_id,title,message,type,dedupe_key) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id';
        }
        $this->pdo->prepare($sql)->execute([$customerId, $title, $message, $type, $dedupeKey]);
    }

    public function startSession(int $bookingId, int $sessionNumber): string
    {
        if ($sessionNumber < 1) {
            throw new InvalidArgumentException('Choose a valid daily session.');
        }
        return $this->atomically(function () use ($bookingId, $sessionNumber): string {
            $booking = $this->lockBooking($bookingId);
            BookingCancellation::assertNotHeld($this->pdo, $booking);
            $sessions = $this->lockedSessions($bookingId);
            $this->assertSequential($sessions, $sessionNumber);
            $session = $sessions[$sessionNumber];
            if ((int)$session['worker_id'] !== $this->userId) {
                throw new DomainException('This daily session is not assigned to you.', 403);
            }
            if (($session['status'] ?? '') !== 'accepted') {
                throw new DomainException('Only an accepted daily session can be started.', 409);
            }
            if (!in_array(($booking['status'] ?? ''), ['accepted', 'arrived', 'in_progress'], true)) {
                throw new DomainException('This booking is not active and cannot start another session.', 409);
            }

            $update = $this->pdo->prepare("UPDATE booking_work_sessions SET status='in_progress', updated_at=CURRENT_TIMESTAMP WHERE id=? AND status='accepted'");
            $update->execute([(int)$session['id']]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Daily session changed; refresh and try again.', 409);
            }

            if (in_array($booking['status'], ['accepted', 'arrived'], true)) {
                $parent = $this->pdo->prepare("UPDATE bookings SET status='in_progress', updated_at=CURRENT_TIMESTAMP WHERE id=? AND status=?");
                $parent->execute([$bookingId, $booking['status']]);
                if ($parent->rowCount() !== 1) {
                    throw new DomainException('Booking changed while starting this session.', 409);
                }
                $this->recordStatusHistory($booking, 'in_progress', 'Worker started multi-day session ' . $sessionNumber . '.');
            }
            return 'in_progress';
        });
    }

    public function completeSession(int $bookingId, int $sessionNumber, string $workerNotes = ''): string
    {
        if ($sessionNumber < 1) {
            throw new InvalidArgumentException('Choose a valid daily session.');
        }
        $workerNotes = trim(strip_tags($workerNotes));
        $workerNotes = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $workerNotes) ?? '';
        if (function_exists('mb_substr')) {
            $workerNotes = mb_substr($workerNotes, 0, 1000, 'UTF-8');
        } else {
            $workerNotes = substr($workerNotes, 0, 1000);
        }
        $workerNotes = trim($workerNotes);
        return $this->atomically(function () use ($bookingId, $sessionNumber, $workerNotes): string {
            $booking = $this->lockBooking($bookingId);
            BookingCancellation::assertNotHeld($this->pdo, $booking);
            $sessions = $this->lockedSessions($bookingId);
            $this->assertSequential($sessions, $sessionNumber);
            $session = $sessions[$sessionNumber];
            if ((int)$session['worker_id'] !== $this->userId) {
                throw new DomainException('This daily session is not assigned to you.', 403);
            }
            if (($session['status'] ?? '') !== 'in_progress') {
                throw new DomainException('Start this daily session before completing it.', 409);
            }
            if (($booking['status'] ?? '') !== 'in_progress') {
                throw new DomainException('The booking must be in progress to complete a daily session.', 409);
            }

            $update = $this->pdo->prepare("UPDATE booking_work_sessions SET status='completed', worker_notes=?, updated_at=CURRENT_TIMESTAMP WHERE id=? AND status='in_progress'");
            $update->execute([$workerNotes !== '' ? $workerNotes : null, (int)$session['id']]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Daily session changed; refresh and try again.', 409);
            }

            $completedCount = 0;
            $activeCount = 0;
            foreach ($sessions as $number => $row) {
                $status = (int)$number === $sessionNumber ? 'completed' : (string)$row['status'];
                if ($status === 'completed') {
                    $completedCount++;
                } elseif (in_array($status, ['pending', 'accepted', 'in_progress'], true)) {
                    $activeCount++;
                }
            }

            $totalDays = (int)$booking['total_days'];
            if ($activeCount > 0) {
                $this->notifyCustomer(
                    (int)$booking['customer_id'],
                    'Daily Session Completed',
                    "Booking #{$bookingId}: Day {$sessionNumber} of {$totalDays} completed.",
                    "multiday-session:{$bookingId}:{$sessionNumber}:completed"
                );
                return 'in_progress';
            }
            if ($completedCount !== $totalDays || count($sessions) !== $totalDays) {
                throw new DomainException('The project cannot be completed because not all scheduled days are complete.', 409);
            }

            if (!empty($booking['accepted_quotation_id'])) {
                $completeAgreedServices = $this->pdo->prepare("
                    UPDATE booking_requested_services
                    SET progress_status='completed', completed_at=CURRENT_TIMESTAMP
                    WHERE booking_id=? AND progress_status<>'cancelled'
                      AND service_id IN (
                          SELECT service_id FROM booking_quotation_services
                          WHERE booking_id=? AND quotation_id=?
                      )
                ");
                $completeAgreedServices->execute([
                    $bookingId,
                    $bookingId,
                    (int)$booking['accepted_quotation_id'],
                ]);
            }

            $parent = $this->pdo->prepare("UPDATE bookings SET status='completed', completed_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP WHERE id=? AND status='in_progress'");
            $parent->execute([$bookingId]);
            if ($parent->rowCount() !== 1) {
                throw new DomainException('Booking changed while completing the final daily session.', 409);
            }
            $this->recordStatusHistory($booking, 'completed', 'All ' . $totalDays . ' multi-day sessions completed.');
            $this->notifyCustomer(
                (int)$booking['customer_id'],
                'Project Completed',
                "Booking #{$bookingId}: All {$totalDays} scheduled days are complete. Review the completed project and proceed with settlement.",
                "multiday-booking:{$bookingId}:completed",
                'review'
            );
            return 'completed';
        });
    }
}
