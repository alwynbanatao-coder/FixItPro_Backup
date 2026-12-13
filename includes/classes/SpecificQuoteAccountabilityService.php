<?php
declare(strict_types=1);
require_once __DIR__ . '/../booking_schedule.php';

require_once __DIR__ . '/BookingPricing.php';
require_once __DIR__ . '/BookingCancellation.php';
require_once __DIR__ . '/ArrivalPolicy.php';
require_once __DIR__ . '/SpecificQuoteTravelService.php';
require_once __DIR__ . '/../audit.php';

/** Phase 5A: Model-aware cancellation, two-way no-show, false-arrival, and 30-day rolling accountability. */
final class SpecificQuoteAccountabilityService {
    private PDO $p;
    /** @var callable():int */
    private $nowSeconds;

    public function __construct(PDO $p, ?callable $nowSeconds = null) {
        $this->p = $p;
        $this->nowSeconds = $nowSeconds ?? static fn(): int => time();
    }

    public static function schemaReady(PDO $p): bool {
        static $ready;
        $ready ??= new WeakMap();
        if (isset($ready[$p])) {
            return true;
        }
        $exists = $p->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            && (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_accountability_incidents'")->fetchColumn() === 1;
        if ($exists) {
            $ready[$p] = true;
        }
        return $exists;
    }

    public static function isLateCancellation(array $booking, int $nowSeconds): bool {
        if (empty($booking['scheduled_at'])) {
            return false;
        }
        $sched = strtotime((string)$booking['scheduled_at']);
        return $sched !== false && $nowSeconds > ($sched - 7200);
    }

    public static function recordLateCancellation(PDO $p, array $booking, int $actorId, string $actorRole, string $reason, int $nowSeconds): ?array {
        if (!self::schemaReady($p) || !in_array($actorRole, ['customer', 'worker'], true) || !self::isLateCancellation($booking, $nowSeconds)) {
            return null;
        }
        $bookingId = (int)$booking['id'];
        $dedupe = "5a:late_cancel:{$bookingId}:{$actorId}";
        $q = $p->prepare("INSERT IGNORE INTO booking_accountability_incidents
            (booking_id, user_id, user_role, reported_by_id, reported_by_role, incident_type, status, dedupe_key, reason, evidence_summary)
            VALUES (?,?,?,?,'system','late_cancellation','reported',?,?,?)");
        $q->execute([
            $bookingId,
            $actorId,
            $actorRole,
            $actorId,
            $dedupe,
            $reason,
            'Cancelled less than 2 hours before scheduled_at (' . (string)$booking['scheduled_at'] . ') prior to departure.',
        ]);
        $sel = $p->prepare('SELECT * FROM booking_accountability_incidents WHERE dedupe_key=?');
        $sel->execute([$dedupe]);
        $inc = $sel->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($inc && $q->rowCount() === 1) {
            self::insertNotice($p, $actorId, 'Late Cancellation Recorded', "Booking #{$bookingId}: Your late cancellation (<2h before appointment) was logged for review. You may submit justification if it was an emergency.", "5a-inc-reported:{$inc['id']}:{$actorId}");
        }
        return $inc;
    }

    public static function listForBooking(PDO $p, int $bookingId): array {
        if ($bookingId <= 0 || !self::schemaReady($p)) {
            return [];
        }
        $q = $p->prepare('SELECT * FROM booking_accountability_incidents WHERE booking_id=? ORDER BY id DESC');
        $q->execute([$bookingId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function listOpenForUser(PDO $p, int $userId): array {
        if ($userId <= 0 || !self::schemaReady($p)) {
            return [];
        }
        $q = $p->prepare("SELECT * FROM booking_accountability_incidents WHERE user_id=? AND status='reported' ORDER BY id DESC");
        $q->execute([$userId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function rolling30DayCount(PDO $p, int $userId): int {
        if ($userId <= 0 || !self::schemaReady($p)) {
            return 0;
        }
        $q = $p->prepare("SELECT COUNT(*) FROM booking_accountability_incidents WHERE user_id=? AND status='confirmed_qualifying' AND created_at>=DATE_SUB(NOW(), INTERVAL 30 DAY)");
        $q->execute([$userId]);
        return (int)$q->fetchColumn();
    }

    public function reportNoShow(int $bookingId, string $reason, bool $recipientConsulted = false): array {
        return $this->atomic(function () use ($bookingId, $reason, $recipientConsulted): array {
            if (!self::schemaReady($this->p)) {
                throw new DomainException('Accountability reporting is unavailable on this schema.', 409);
            }
            $u = $this->actor(['customer', 'worker']);
            $uid = (int)$u['id'];
            $role = (string)$u['role'];
            $reason = trim($reason);
            if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
                throw new InvalidArgumentException('Provide a no-show report reason (10–1000 characters).');
            }

            $b = $this->lockBooking($bookingId, $role, $uid);
            BookingCancellation::assertNotHeld($this->p, $b);
            $sched = !empty($b['scheduled_at']) ? strtotime((string)$b['scheduled_at']) : false;
            $now = ($this->nowSeconds)();
            if ($sched === false || $now < ($sched + 900)) {
                throw new DomainException('No-show reports are available after the 15-minute grace period past the scheduled time.', 409);
            }

            $auth = $this->latestTravelAuthForUpdate($bookingId);
            if ($role === 'customer') {
                if (($b['status'] ?? '') !== 'accepted') {
                    throw new DomainException('Worker no-show reports require an accepted booking without confirmed arrival.', 409);
                }
                if ($auth && !empty($auth['worker_arrival_confirmed_at'])) {
                    throw new DomainException('The worker recorded arrival; use false-arrival dispute if they are not at the destination.', 409);
                }
                if (ArrivalPolicy::coordinates($b['lat'] ?? null, $b['lng'] ?? null)) {
                    $locStmt = $this->p->prepare('SELECT lat, lng, UNIX_TIMESTAMP(updated_at) AS ts FROM worker_locations WHERE worker_id=?');
                    $locStmt->execute([(int)$b['worker_id']]);
                    $loc = $locStmt->fetch(PDO::FETCH_ASSOC);
                    if ($loc && ArrivalPolicy::coordinates($loc['lat'], $loc['lng'])
                        && ($now - (int)$loc['ts']) <= 300
                        && ArrivalPolicy::distance((float)$b['lat'], (float)$b['lng'], (float)$loc['lat'], (float)$loc['lng']) <= ArrivalPolicy::specificQuoteRadiusMeters()) {
                        throw new DomainException('Recent worker location activity near the destination prevents filing a worker no-show report.', 409);
                    }
                }
                $subjectId = (int)$b['worker_id'];
                $subjectRole = 'worker';
                $type = 'worker_no_show';
                $dedupe = "5a:worker_noshow:{$bookingId}";
                $evidence = 'Reported >=15m after scheduled_at without worker arrival confirmation.';
            } else {
                if (!in_array(($b['status'] ?? ''), ['accepted', 'arrived'], true)) {
                    throw new DomainException('Customer no-show reports require an active accepted or arrived booking.', 409);
                }
                if (!$auth || (empty($auth['worker_arrival_confirmed_at']) && empty($b['travel_started_at']))) {
                    throw new DomainException('Record departure or arrival before reporting a customer no-show.', 409);
                }
                $subjectId = (int)$b['customer_id'];
                $subjectRole = 'customer';
                $type = 'customer_no_show';
                $dedupe = "5a:customer_noshow:{$bookingId}";
                $evidence = 'Reported >=15m after scheduled_at following worker travel/arrival' . (!empty($b['recipient_name']) ? ' (third-party recipient booking).' : '.');
            }

            // Close booking cleanly while preserving departure/arrival/quotation evidence.
            $this->p->prepare("UPDATE booking_travel_authorizations SET status='withdrawn', withdrawn_at=COALESCE(withdrawn_at, NOW()), withdrawn_by=COALESCE(withdrawn_by, ?), withdrawal_reason=COALESCE(withdrawal_reason, ?) WHERE booking_id=? AND status IN ('requested','confirmed','departed')")
                ->execute([$uid, 'No-show report: ' . mb_substr($reason, 0, 450), $bookingId]);
            $this->p->prepare("UPDATE booking_quotations SET status='withdrawn', decided_at=NOW(), decision_reason=? WHERE booking_id=? AND status='offered'")
                ->execute(['No-show report: ' . mb_substr($reason, 0, 450), $bookingId]);
            $this->p->prepare("UPDATE bookings SET status='cancelled', cancelled_by=?, requires_admin_review=1, updated_at=NOW() WHERE id=? AND status IN ('accepted','arrived')")
                ->execute([$role, $bookingId]);
            syncBookingWorkSessionStatus($this->p, $bookingId, 'cancelled');
            $this->recordHistory($b, $uid, $role, 'cancelled', "No-show allegation ({$type}) reported for administrator review: {$reason}");

            $this->p->prepare("INSERT IGNORE INTO booking_accountability_incidents
                (booking_id, user_id, user_role, reported_by_id, reported_by_role, incident_type, status, dedupe_key, reason, evidence_summary)
                VALUES (?,?,?,?,?,?,'reported',?,?,?)")
                ->execute([$bookingId, $subjectId, $subjectRole, $uid, $role, $type, $dedupe, $reason, $evidence]);
            $sel = $this->p->prepare('SELECT * FROM booking_accountability_incidents WHERE dedupe_key=?');
            $sel->execute([$dedupe]);
            $inc = $sel->fetch(PDO::FETCH_ASSOC);

            self::insertNotice($this->p, $subjectId, 'No-Show Report Filed', "Booking #{$bookingId}: A {$type} report was filed for administrator review. You may submit a dispute or explanation.", "5a-noshow:{$inc['id']}:{$subjectId}");
            $this->notifyAdmins('Specific-Quote No-Show Report', "Booking #{$bookingId}: {$role} filed {$type}: {$reason}", "5a-noshow:{$inc['id']}:admin");
            return $inc;
        });
    }

    public function reportFalseArrival(int $bookingId, string $reason, bool $recipientConsulted = false): array {
        return $this->atomic(function () use ($bookingId, $reason, $recipientConsulted): array {
            if (!self::schemaReady($this->p)) {
                throw new DomainException('Accountability reporting is unavailable on this schema.', 409);
            }
            $u = $this->actor(['customer']);
            $uid = (int)$u['id'];
            $reason = trim($reason);
            if (mb_strlen($reason) < 10 || mb_strlen($reason) > 1000) {
                throw new InvalidArgumentException('Provide a false-arrival dispute reason (10–1000 characters).');
            }
            $b = $this->lockBooking($bookingId, 'customer', $uid);
            if (!in_array(($b['status'] ?? ''), ['accepted', 'arrived'], true)) {
                throw new DomainException('False-arrival disputes require an active accepted or arrived booking.', 409);
            }
            if (!empty($b['recipient_name']) && !$recipientConsulted) {
                throw new DomainException('Consult with your authorized recipient before reporting a false arrival.', 409);
            }
            $auth = $this->latestTravelAuthForUpdate($bookingId);
            if (!$auth || empty($auth['worker_arrival_confirmed_at'])) {
                throw new DomainException('No worker arrival record exists to dispute.', 409);
            }
            $dedupe = "5a:false_arrival:{$bookingId}";
            $evidence = 'Worker arrival method: ' . ($auth['worker_arrival_method'] ?? 'unknown')
                . ($auth['worker_fix_distance_m'] !== null ? " (GPS dist {$auth['worker_fix_distance_m']}m)" : ' (manual fallback)');
            $this->p->prepare("INSERT IGNORE INTO booking_accountability_incidents
                (booking_id, user_id, user_role, reported_by_id, reported_by_role, incident_type, status, dedupe_key, reason, evidence_summary)
                VALUES (?,?,?,?,'customer','false_arrival','reported',?,?,?)")
                ->execute([$bookingId, (int)$b['worker_id'], 'worker', $uid, $dedupe, $reason, $evidence]);
            $this->p->prepare('UPDATE bookings SET requires_admin_review=1, updated_at=NOW() WHERE id=?')->execute([$bookingId]);
            $this->recordHistory($b, $uid, 'customer', (string)$b['status'], 'Customer reported false arrival for administrator review: ' . $reason);

            $sel = $this->p->prepare('SELECT * FROM booking_accountability_incidents WHERE dedupe_key=?');
            $sel->execute([$dedupe]);
            $inc = $sel->fetch(PDO::FETCH_ASSOC);
            self::insertNotice($this->p, (int)$b['worker_id'], 'Arrival Disputed', "Booking #{$bookingId}: The customer disputed your arrival report. An administrator will review the evidence.", "5a-false-arrival:{$inc['id']}:worker");
            $this->notifyAdmins('Specific-Quote False Arrival Dispute', "Booking #{$bookingId}: Customer reported false arrival: {$reason}", "5a-false-arrival:{$inc['id']}:admin");
            return $inc;
        });
    }

    public function disputeIncident(int $incidentId, string $disputeText): array {
        return $this->atomic(function () use ($incidentId, $disputeText): array {
            $u = $this->actor(['customer', 'worker']);
            $uid = (int)$u['id'];
            $disputeText = trim($disputeText);
            if (mb_strlen($disputeText) < 5 || mb_strlen($disputeText) > 1000) {
                throw new InvalidArgumentException('Provide a justification or dispute explanation (5–1000 characters).');
            }
            $q = $this->p->prepare('SELECT * FROM booking_accountability_incidents WHERE id=? FOR UPDATE');
            $q->execute([$incidentId]);
            $inc = $q->fetch(PDO::FETCH_ASSOC);
            if (!$inc || (int)$inc['user_id'] !== $uid) {
                throw new DomainException('Accountability incident not found or access denied.', 403);
            }
            if ($inc['status'] === 'disputed') {
                return $inc;
            }
            if ($inc['status'] !== 'reported') {
                throw new DomainException('This incident has already been resolved.', 409);
            }
            $this->p->prepare("UPDATE booking_accountability_incidents SET status='disputed', dispute_text=?, disputed_at=NOW() WHERE id=? AND status='reported'")
                ->execute([$disputeText, $incidentId]);
            $this->notifyAdmins('Accountability Incident Disputed', "Incident #{$incidentId} (Booking #{$inc['booking_id']}): Subject submitted justification/dispute: {$disputeText}", "5a-dispute:{$incidentId}:admin");
            $q->execute([$incidentId]);
            return $q->fetch(PDO::FETCH_ASSOC);
        });
    }

    public function resolveIncident(int $incidentId, string $decision, string $adminNotes): array {
        if (!in_array($decision, ['confirmed_qualifying', 'justified_excluded', 'dismissed'], true)) {
            throw new InvalidArgumentException('Invalid resolution decision.');
        }
        $adminNotes = trim($adminNotes);
        if (mb_strlen($adminNotes) < 5 || mb_strlen($adminNotes) > 1000) {
            throw new InvalidArgumentException('Provide administrator resolution notes (5–1000 characters).');
        }
        return $this->atomic(function () use ($incidentId, $decision, $adminNotes): array {
            $admin = $this->actor(['admin']);
            $adminId = (int)$admin['id'];
            $subStmt = $this->p->prepare('SELECT user_id FROM booking_accountability_incidents WHERE id=?');
            $subStmt->execute([$incidentId]);
            $subjectUserId = $subStmt->fetchColumn();
            if ($subjectUserId === false) {
                throw new DomainException('Accountability incident not found.', 404);
            }
            // Consistent lock order: users (subject) -> booking_accountability_incidents (serializes per-user 30d counts).
            $this->p->prepare('SELECT id FROM users WHERE id=? FOR UPDATE')->execute([(int)$subjectUserId]);
            $q = $this->p->prepare('SELECT * FROM booking_accountability_incidents WHERE id=? FOR UPDATE');
            $q->execute([$incidentId]);
            $inc = $q->fetch(PDO::FETCH_ASSOC);
            if (!$inc) {
                throw new DomainException('Accountability incident not found.', 404);
            }
            if (!in_array($inc['status'], ['reported', 'disputed'], true)) {
                throw new DomainException('This incident has already been resolved.', 409);
            }

            $count = null;
            $action = 'none';
            if ($decision === 'confirmed_qualifying') {
                $cStmt = $this->p->prepare("SELECT COUNT(*) FROM booking_accountability_incidents WHERE user_id=? AND status='confirmed_qualifying' AND created_at>=DATE_SUB(NOW(), INTERVAL 30 DAY) FOR UPDATE");
                $cStmt->execute([(int)$inc['user_id']]);
                $count = (int)$cStmt->fetchColumn() + 1;
                $action = match (true) {
                    $count <= 2 => 'reminder',
                    $count === 3 => 'warning',
                    $count === 4 => 'admin_review',
                    default => 'case_updated',
                };
            }

            $this->p->prepare('UPDATE booking_accountability_incidents SET status=?, admin_id=?, admin_notes=?, resolved_at=NOW(), rolling_30d_count=?, threshold_action=? WHERE id=?')
                ->execute([$decision, $adminId, $adminNotes, $count, $action, $incidentId]);
            recordAdminAudit($this->p, $adminId, 'accountability.' . $decision, 'booking_accountability_incident', $incidentId, $adminNotes, ['status' => $inc['status']], ['status' => $decision, 'rolling_30d_count' => $count, 'threshold_action' => $action]);

            if ($decision === 'confirmed_qualifying') {
                $title = match ($action) {
                    'reminder' => 'Accountability Reminder',
                    'warning' => 'Accountability Warning (3rd Incident in 30 Days)',
                    'admin_review' => 'Accountability Review Opened (4th Incident in 30 Days)',
                    default => 'Accountability Review Case Updated',
                };
                self::insertNotice($this->p, (int)$inc['user_id'], $title, "Booking #{$inc['booking_id']}: Confirmed qualifying {$inc['incident_type']} (#{$count} in 30 days). Notes: {$adminNotes}", "5a-resolved:{$incidentId}:{$inc['user_id']}");
                if (in_array($action, ['admin_review', 'case_updated'], true)) {
                    $this->notifyAdmins($title, "User #{$inc['user_id']} ({$inc['user_role']}) reached {$count} qualifying incidents in 30 days (Incident #{$incidentId}). Manual review required; no automatic suspension applied.", "5a-threshold:{$incidentId}:admin");
                }
            } else {
                self::insertNotice($this->p, (int)$inc['user_id'], 'Incident Excluded / Dismissed', "Booking #{$inc['booking_id']}: Your {$inc['incident_type']} report was marked {$decision} and does not count toward 30-day totals. Notes: {$adminNotes}", "5a-resolved:{$incidentId}:{$inc['user_id']}");
            }

            $q->execute([$incidentId]);
            return $q->fetch(PDO::FETCH_ASSOC);
        });
    }

    private function atomic(callable $fn) {
        $started = !$this->p->inTransaction();
        if ($started) {
            $this->p->beginTransaction();
        }
        try {
            $res = $fn();
            if ($started && $this->p->inTransaction()) {
                $this->p->commit();
            }
            return $res;
        } catch (Throwable $e) {
            if ($started && $this->p->inTransaction()) {
                $this->p->rollBack();
            }
            throw $e;
        }
    }

    private function actor(array $allowedRoles): array {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) {
            throw new DomainException('Authentication required.', 401);
        }
        $q = $this->p->prepare('SELECT id, role, is_active FROM users WHERE id=? FOR UPDATE');
        $q->execute([$uid]);
        $u = $q->fetch(PDO::FETCH_ASSOC);
        if (!$u || !(bool)$u['is_active'] || !in_array($u['role'], $allowedRoles, true)) {
            throw new DomainException('Unauthorized.', 403);
        }
        return $u;
    }

    private function lockBooking(int $bookingId, string $role, int $uid): array {
        $q = $this->p->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');
        $q->execute([$bookingId]);
        $b = $q->fetch(PDO::FETCH_ASSOC);
        if (!$b || ($b['booking_model'] ?? 'legacy_hourly') !== 'specific_quote') {
            throw new DomainException('Specific-service booking not found.', 404);
        }
        if ($role === 'worker' && (int)$b['worker_id'] !== $uid) {
            throw new DomainException('Not your booking.', 403);
        }
        if ($role === 'customer' && (int)$b['customer_id'] !== $uid) {
            throw new DomainException('Not your booking.', 403);
        }
        return $b;
    }

    private function latestTravelAuthForUpdate(int $bookingId): ?array {
        $q = $this->p->prepare('SELECT * FROM booking_travel_authorizations WHERE booking_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $q->execute([$bookingId]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function recordHistory(array $b, int $actorId, string $actorRole, string $toStatus, string $reason): void {
        $this->p->prepare('INSERT INTO booking_status_history(booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,?,?,?,?,?)')
            ->execute([(int)$b['id'], (string)$b['status'], $toStatus, $actorId, $actorRole, $reason]);
    }

    private function notifyAdmins(string $title, string $message, string $dedupePrefix): void {
        $admins = $this->p->query("SELECT id FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($admins as $adminId) {
            self::insertNotice($this->p, (int)$adminId, $title, $message, $dedupePrefix . ':' . (int)$adminId);
        }
    }

    private static function insertNotice(PDO $p, int $recipientId, string $title, string $message, string $dedupeKey): void {
        $p->prepare("INSERT IGNORE INTO notifications(user_id, title, message, type, dedupe_key) VALUES (?,?,?,'booking',?)")
            ->execute([$recipientId, $title, $message, $dedupeKey]);
    }
}
