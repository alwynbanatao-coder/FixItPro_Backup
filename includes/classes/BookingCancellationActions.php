<?php
require_once __DIR__ . '/../audit.php';

/** Runs under BookingService's worker-profile and booking locks. */
trait BookingCancellationActions
{
    public function changeCancellation(int $bookingId, string $action, array $input): string
    {
        return $this->atomically(function () use ($bookingId, $action, $input): string {
            $booking = $this->lockBookingForUpdate($bookingId, true);
            if (!$booking) throw new DomainException(BookingCancellation::NO_ACCESS, 403);
            return $this->applyCancellation($booking, $action, $input);
        });
    }

    protected function cancellationNow(): DateTimeImmutable
    {
        return BookingCancellation::now();
    }

    private function applyCancellation(array $booking, string $action, array $input): string
    {
        $system = $this->role === 'system' && $this->userId === 0 && $action === 'escalate_cancellation';
        $admin = $this->role === 'admin';
        $party = in_array($this->role, ['customer','worker'], true)
            && (int)$booking[$this->role . '_id'] === $this->userId;
        if (!$system) {
            if (!$party && !$admin) throw new DomainException(BookingCancellation::NO_ACCESS, 403);
            $account = $this->pdo->prepare('SELECT id FROM users WHERE id=? AND role=? AND is_active=1 LOCK IN SHARE MODE');
            $account->execute([$this->userId,$this->role]);
            if (!$account->fetchColumn()) throw new DomainException(BookingCancellation::NO_ACCESS, 403);
        }
        if (!BookingCancellation::isGoverned($booking)) throw new DomainException(BookingCancellation::CONFLICT, 409);

        $key = $input['case_request_key'] ?? '';
        $note = $input['reason'] ?? '';
        $decision = $input['decision'] ?? '';
        $reviewed = $input['reviewed_stop'] ?? '';
        $stopped = $input['work_stopped'] ?? '';
        $caseId = filter_var($input['case_id'] ?? '0', FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        if (!is_string($key) || !preg_match('/\A[0-9a-f]{32}\z/', $key)
            || !is_string($note) || mb_strlen($note) > 1000 || !is_string($decision)
            || !is_string($reviewed) || !is_string($stopped) || $caseId === false) {
            throw new DomainException(BookingCancellation::BAD_REQUEST, 422);
        }
        $note = trim($note);
        $cash = BookingCancellation::amount($input['cash_reported'] ?? null);
        $materials = BookingCancellation::amount($input['materials_reported'] ?? null);
        $id = (int)$booking['id'];
        $fingerprint = hash('sha256', json_encode([$this->userId,$this->role,$action,$caseId,$note,$decision,$reviewed,
            $stopped,$cash,$materials], JSON_THROW_ON_ERROR));
        $replay = $this->pdo->prepare('SELECT fingerprint,result FROM booking_cancellation_events WHERE booking_id=? AND request_key=? FOR UPDATE');
        $replay->execute([$id,$key]);
        if ($existing = $replay->fetch()) {
            if (!hash_equals($existing['fingerprint'], $fingerprint)) {
                throw new DomainException(BookingCancellation::REPLAY_CONFLICT, 409);
            }
            return $existing['result'];
        }

        $case = BookingCancellation::activeCase($this->pdo, $booking, true);
        $now = $this->cancellationNow();
        $stamp = $now->format('Y-m-d H:i:s.v');
        $status = $booking['status'];
        $notifyAdmins = false;
        if (in_array($action, ['cancel_now','request_cancellation','request_early_termination'], true)) {
            if ($case) throw new DomainException(BookingCancellation::HOLD, 409);
            $early = $action === 'request_early_termination';
            $immediate = $action === 'cancel_now';
            if (!$party && !($admin && $immediate)) throw new DomainException(BookingCancellation::NO_ACCESS, 403);
            if ($immediate && ($status === 'in_progress' || BookingCancellation::afterTravel($booking))) {
                throw new DomainException(BookingCancellation::CASE_REQUIRED, 409);
            }
            if (($immediate && $status !== 'accepted' && !(in_array($this->role,['customer','admin'],true)
                && (in_array($status,['pending','reschedule_requested'],true) || ($admin && $status === 'overdue'))))
                || ($early && $status !== 'in_progress')
                || (!$immediate && !$early && !(in_array($status,['accepted','arrived'],true) && BookingCancellation::afterTravel($booking)))) {
                throw new DomainException(BookingCancellation::CONFLICT, 409);
            }
            if ((!$immediate || $status === 'accepted' || $admin) && $note === '') {
                throw new DomainException(BookingCancellation::BAD_REQUEST, 422);
            }
            $elapsed = null;
            if ($early) {
                if ($stopped !== '1' || empty($booking['started_at'])) throw new DomainException(BookingCancellation::BAD_REQUEST, 422);
                $elapsed = $now->getTimestamp() - BookingCancellation::localTime($booking['started_at'])->getTimestamp();
                if ($elapsed < 0) throw new DomainException(BookingCancellation::CONFLICT, 409);
            }
            $result = $immediate ? 'cancelled' : ($early ? 'pending_admin' : 'pending_counterparty');
            $insert = $this->pdo->prepare('INSERT INTO booking_cancellation_cases
                (booking_id,initiator_id,initiator_role,case_type,state,original_status,scheduled_snapshot,travel_snapshot,
                 travel_session_snapshot_ms,arrival_snapshot,work_start_snapshot,reason,is_late,opened_at,reply_due_at,
                 closed_at,work_stopped_at,elapsed_seconds,resolution)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $insert->execute([$id,$this->userId,$this->role,$early ? 'early_termination' : 'cancellation',
                $immediate ? 'resolved' : $result,$status,$booking['scheduled_at'],$booking['travel_started_at'],
                $booking['travel_started_at_ms'],$booking['arrival_verified_at'],$booking['started_at'],$note,
                $immediate && BookingCancellation::late($booking,$now) ? 1 : 0,$stamp,
                $result === 'pending_counterparty' ? $now->modify('+24 hours')->format('Y-m-d H:i:s.v') : null,
                $immediate ? $stamp : null,$early ? $stamp : null,$elapsed,$immediate ? 'cancelled' : null]);
            $caseId = (int)$this->pdo->lastInsertId();
            if ($immediate) $this->finalizeCancellation($booking, 'cancelled', $note);
            $notifyAdmins = $early;
        } else {
            if (!$case || (int)$case['id'] !== $caseId) throw new DomainException(BookingCancellation::CONFLICT, 409);
            $waiting = $case['state'] === 'pending_counterparty';
            $due = $waiting && $case['reply_due_at'] <= $stamp;
            $initiator = (int)$case['initiator_id'] === $this->userId;
            $early = $case['case_type'] === 'early_termination';
            $reviewedStamp = null;
            $reviewedElapsed = null;
            $resolution = null;
            $next = $case['state'];
            switch ($action) {
                case 'agree_cancellation':
                case 'dispute_cancellation':
                    if (!$party || $initiator || !$waiting) throw new DomainException(BookingCancellation::CONFLICT, 409);
                    if ($action === 'dispute_cancellation' && $note === '') throw new DomainException(BookingCancellation::BAD_REQUEST, 422);
                    if ($due || $action === 'dispute_cancellation') {
                        $next = 'pending_admin';
                        $notifyAdmins = true;
                    } else {
                        $next = 'resolved';
                        $resolution = 'cancelled';
                    }
                    break;
                case 'withdraw_cancellation':
                    if (!$party || !$initiator || !$waiting || $due) throw new DomainException(BookingCancellation::CONFLICT, 409);
                    $next = $resolution = 'withdrawn';
                    break;
                case 'cancellation_statement':
                    if (!$party || $waiting || ($note === '' && $cash === null && $materials === null)) {
                        throw new DomainException(BookingCancellation::CONFLICT, 409);
                    }
                    break;
                case 'escalate_cancellation':
                    if (!$system || !$due) throw new DomainException(BookingCancellation::CONFLICT, 409);
                    $next = 'pending_admin';
                    $notifyAdmins = true;
                    break;
                case 'resolve_cancellation':
                    if (!$admin || $waiting) throw new DomainException(BookingCancellation::NO_ACCESS, 403);
                    if ($note === '' || !in_array($decision, $early ? ['ended_early'] : ['cancelled','rejected'], true)) {
                        throw new DomainException(BookingCancellation::BAD_REQUEST, 422);
                    }
                    if ($reviewed !== '') {
                        if (!$early) throw new DomainException(BookingCancellation::BAD_REQUEST, 422);
                        $stop = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $reviewed, new DateTimeZone('Asia/Manila'));
                        if (!$stop || $stop->format('Y-m-d\TH:i') !== $reviewed) throw new DomainException(BookingCancellation::BAD_REQUEST, 422);
                        $reviewedElapsed = $stop->getTimestamp() - BookingCancellation::localTime($case['work_start_snapshot'])->getTimestamp();
                        if ($reviewedElapsed < 0 || $stop > $now) throw new DomainException(BookingCancellation::BAD_REQUEST, 422);
                        $reviewedStamp = $stop->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
                    }
                    $next = 'resolved';
                    $resolution = $decision;
                    break;
                default:
                    throw new DomainException(BookingCancellation::NO_ACCESS, 403);
            }
            if ($next !== $case['state']) {
                $update = $this->pdo->prepare('UPDATE booking_cancellation_cases SET state=?,resolution=?,closed_at=?,
                    reviewed_stop_at=?,reviewed_elapsed_seconds=? WHERE id=?');
                $update->execute([$next,$resolution,$resolution === null ? null : $stamp,$reviewedStamp,$reviewedElapsed,$caseId]);
            }
            if ($action === 'resolve_cancellation' && $admin) {
                recordAdminAudit(
                    $this->pdo,
                    $this->userId,
                    'booking.cancellation_case_resolved',
                    'booking_cancellation_case',
                    $caseId,
                    $note,
                    ['state' => $case['state'], 'resolution' => $case['resolution']],
                    ['state' => $next, 'resolution' => $resolution, 'booking_id' => $id, 'decision' => $decision]
                );
            }
            if (in_array($resolution, ['cancelled','ended_early'], true)) {
                $this->finalizeCancellation($booking, $resolution, $note);
            }
            $result = $resolution ?? $next;
        }

        $event = BookingCancellation::event($this->pdo,$caseId,$id,$system ? null : $this->userId,$this->role,
            $action,$key,$fingerprint,$result,$note,$cash,$materials);
        $message = match ($result) {
            'cancelled' => 'The booking was cancelled. No cancellation fee applies.',
            'ended_early' => 'The administrator recorded that work ended early. View the decision in the booking.',
            'withdrawn' => 'The cancellation request was withdrawn. The booking can continue.',
            'rejected' => 'The administrator rejected the cancellation request. The booking can continue.',
            'pending_counterparty' => 'A cancellation request is waiting for your response. The booking is paused.',
            default => 'A cancellation case was updated and requires administrator review.',
        };
        BookingCancellation::notifyEvent($this->pdo,$booking,$caseId,$event,$message,$notifyAdmins);
        return $result;
    }

    private function finalizeCancellation(array $booking, string $outcome, string $reason): void
    {
        $this->pdo->prepare('UPDATE bookings SET cancelled_by=?,proposed_time=NULL,proposal_expires_at=NULL,
            pending_expires_at=NULL,travel_started_at=NULL,travel_started_at_ms=NULL WHERE id=?')
            ->execute([$outcome === 'cancelled' ? $this->role : null,$booking['id']]);
        $publicReason = $this->role === 'admin'
            ? ($outcome === 'ended_early' ? 'An administrator recorded that work ended early.' : 'An administrator cancelled this booking.')
            : $reason;
        $this->updateStatus((int)$booking['id'],$outcome,$booking['status'],$publicReason);
        $this->closePendingArrivalRequests((int)$booking['id'],'Booking ended before manual arrival could be confirmed.');
    }
}
