<?php
declare(strict_types=1);

require_once __DIR__ . '/BookingPricing.php';
require_once __DIR__ . '/../booking_schedule.php';
require_once __DIR__ . '/../numeric_validation.php';

/** Phase 5C: Dual-blind two-way ratings and reviews for specific-quote bookings. */
final class SpecificQuoteReviewService {
    private PDO $p;

    public function __construct(PDO $p) {
        $this->p = $p;
    }

    public static function schemaReady(PDO $p): bool {
        static $ready;
        $ready ??= new WeakMap();
        if (isset($ready[$p])) {
            return true;
        }
        $exists = $p->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            && (int)$p->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reviews' AND COLUMN_NAME='reviewer_role'")->fetchColumn() === 1;
        if ($exists) {
            $ready[$p] = true;
        }
        return $exists;
    }

    public static function publishedWorkerReviewSql(PDO $p, string $alias = ''): string {
        $px = $alias !== '' ? $alias . '.' : '';
        return self::schemaReady($p)
            ? "{$px}is_hidden = 0 AND {$px}is_published = 1 AND {$px}reviewer_role = 'customer'"
            : "{$px}is_hidden = 0";
    }

    public static function recalculateWorkerAvgRating(PDO $p, int $workerUserId): void {
        $filter = self::publishedWorkerReviewSql($p);
        $q = $p->prepare("UPDATE worker_profiles SET avg_rating = COALESCE((SELECT ROUND(AVG(rating), 2) FROM reviews WHERE worker_id = ? AND {$filter}), 0.00) WHERE user_id = ?");
        $q->execute([$workerUserId, $workerUserId]);
    }

    public static function eligibilityForBooking(PDO $p, int $bookingId): array {
        if ($bookingId <= 0 || !self::schemaReady($p)) {
            return ['eligible' => false, 'deadline_at' => null, 'reason' => 'Reviews are unavailable.'];
        }
        $scheduleSchema = bookingScheduleSchema($p);
        $totalDaysSql = isset($scheduleSchema['bookings']['total_days']) ? 'total_days' : '1 AS total_days';
        $q = $p->prepare('SELECT id, customer_id, worker_id, status, booking_model, updated_at, completed_at, ' . $totalDaysSql . ' FROM bookings WHERE id = ?');
        $q->execute([$bookingId]);
        $b = $q->fetch(PDO::FETCH_ASSOC);
        if (!$b || ($b['booking_model'] ?? 'legacy_hourly') !== 'specific_quote') {
            return ['eligible' => false, 'deadline_at' => null, 'reason' => 'Not a specific-quote booking.'];
        }
        $svcStmt = $p->prepare("SELECT COUNT(*) FROM booking_requested_services WHERE booking_id = ? AND progress_status = 'completed'");
        $svcStmt->execute([$bookingId]);
        $completedSvcs = (int)$svcStmt->fetchColumn();
        if ((int)$b['total_days'] > 1
            && ($b['status'] ?? '') === 'completed'
            && !empty($b['completed_at'])
            && $completedSvcs > 0
            && isset($scheduleSchema['booking_work_sessions']['booking_id'], $scheduleSchema['booking_work_sessions']['status'])) {
            $sessionCounts = $p->prepare("SELECT COUNT(*) AS total_sessions,
                    SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) AS completed_sessions
                FROM booking_work_sessions WHERE booking_id=?");
            $sessionCounts->execute([$bookingId]);
            $counts = $sessionCounts->fetch(PDO::FETCH_ASSOC) ?: [];
            if ((int)($counts['total_sessions'] ?? 0) === (int)$b['total_days']
                && (int)($counts['completed_sessions'] ?? 0) === (int)$b['total_days']) {
                $deadlineAt = date('Y-m-d H:i:s', strtotime((string)$b['completed_at'] . ' +7 days'));
                return ['eligible' => true, 'deadline_at' => $deadlineAt, 'reason' => ''];
            }
        }
        $aq = $p->prepare('SELECT work_started_at, completion_status, worker_completion_submitted_at, customer_completion_confirmed_at FROM booking_travel_authorizations WHERE booking_id = ? ORDER BY id DESC LIMIT 1');
        $aq->execute([$bookingId]);
        $auth = $aq->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$auth || empty($auth['work_started_at'])) {
            return ['eligible' => false, 'deadline_at' => null, 'reason' => 'Reviews require actual service work to have started.'];
        }
        $compStatus = (string)($auth['completion_status'] ?? 'none');
        if ($completedSvcs <= 0) {
            return ['eligible' => false, 'deadline_at' => null, 'reason' => 'Reviews require actual service work to have been completed.'];
        }

        $adminResolvedAt = null;
        if ((int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_settlements'")->fetchColumn() === 1) {
            $admStmt = $p->prepare("SELECT MAX(admin_resolved_at) FROM booking_settlements WHERE booking_id = ? AND status = 'admin_resolved' AND admin_resolved_at IS NOT NULL");
            $admStmt->execute([$bookingId]);
            $admVal = $admStmt->fetchColumn();
            if (is_string($admVal) && $admVal !== '') {
                $adminResolvedAt = $admVal;
            }
        }

        $eligible = false;
        $base = null;
        if ($b['status'] === 'completed' && $compStatus === 'confirmed' && !empty($auth['customer_completion_confirmed_at'])) {
            $eligible = true;
            $base = (string)$auth['customer_completion_confirmed_at'];
        } elseif ($b['status'] === 'cancelled') {
            if ($compStatus === 'confirmed' && !empty($auth['customer_completion_confirmed_at'])) {
                $eligible = true;
                $base = (string)$auth['customer_completion_confirmed_at'];
            } elseif ($adminResolvedAt !== null && !in_array($compStatus, ['submitted', 'disputed'], true)) {
                $eligible = true;
                $base = $adminResolvedAt;
            }
        }
        if (!$eligible || $base === null) {
            return ['eligible' => false, 'deadline_at' => null, 'reason' => 'Reviews open only after mutually verified or appropriately resolved work completion.'];
        }
        $deadlineAt = date('Y-m-d H:i:s', strtotime($base . ' +7 days'));
        return ['eligible' => true, 'deadline_at' => $deadlineAt, 'reason' => ''];
    }

    public function submitOrEditReview(int $bookingId, mixed $rawRating, mixed $rawComment = ''): array {
        $rating = validatedInteger($rawRating, 'Review rating', 1, 5);
        if (!is_string($rawComment)) {
            throw new InvalidArgumentException('Please provide valid review feedback.');
        }
        $comment = trim($rawComment);
        if (mb_strlen($comment) > 2000) {
            throw new InvalidArgumentException('Review feedback must be 2000 characters or fewer.');
        }

        return $this->atomic(function () use ($bookingId, $rating, $comment): array {
            if (!self::schemaReady($this->p)) {
                throw new DomainException('Dual-blind reviews are unavailable on this schema.', 409);
            }
            $u = $this->actor(['customer', 'worker']);
            $uid = (int)$u['id'];
            $role = (string)$u['role'];

            // Consistent lock order: worker_profiles -> bookings -> travel_auth -> reviews
            $bPre = $this->p->prepare('SELECT worker_id FROM bookings WHERE id = ?');
            $bPre->execute([$bookingId]);
            $wIdPre = (int)$bPre->fetchColumn();
            if ($wIdPre > 0) {
                $wpLock = $this->p->prepare('SELECT id FROM worker_profiles WHERE user_id = ? FOR UPDATE');
                $wpLock->execute([$wIdPre]);
                $wpLock->fetchColumn();
            }

            $bq = $this->p->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $bq->execute([$bookingId]);
            $b = $bq->fetch(PDO::FETCH_ASSOC);
            if (!$b || ($b['booking_model'] ?? 'legacy_hourly') !== 'specific_quote') {
                throw new DomainException('Specific-service booking not found.', 404);
            }
            if ($role === 'customer' && (int)$b['customer_id'] !== $uid) {
                throw new DomainException('Not your booking.', 403);
            }
            if ($role === 'worker' && (int)$b['worker_id'] !== $uid) {
                throw new DomainException('Not your booking.', 403);
            }

            $elig = self::eligibilityForBooking($this->p, $bookingId);
            if (!$elig['eligible'] || empty($elig['deadline_at'])) {
                throw new DomainException($elig['reason'] ?: 'This booking is not eligible for review.', 409);
            }
            $now = (string)$this->p->query('SELECT NOW()')->fetchColumn();
            $rq = $this->p->prepare('SELECT * FROM reviews WHERE booking_id = ? FOR UPDATE');
            $rq->execute([$bookingId]);
            $all = $rq->fetchAll(PDO::FETCH_ASSOC);
            $effectiveDeadline = $elig['deadline_at'];
            foreach ($all as $r) {
                if (!empty($r['review_deadline_at']) && $r['review_deadline_at'] < $effectiveDeadline) {
                    $effectiveDeadline = (string)$r['review_deadline_at'];
                }
            }
            if ($now >= $effectiveDeadline) {
                self::publishExpiredReviews($this->p, $bookingId);
                throw new DomainException('The 7-day review window has closed.', 409);
            }
            $own = null;
            foreach ($all as $row) {
                if (($row['reviewer_role'] ?? 'customer') === $role) {
                    $own = $row;
                }
            }

            if ($own) {
                if ((int)$own['is_published'] === 1) {
                    throw new DomainException('Published reviews cannot be edited.', 409);
                }
                $this->p->prepare('UPDATE reviews SET rating = ?, comment = ?, edited_at = NOW() WHERE id = ? AND is_published = 0')
                    ->execute([$rating, $comment !== '' ? $comment : null, (int)$own['id']]);
            } else {
                $this->p->prepare("INSERT INTO reviews (booking_id, customer_id, worker_id, reviewer_role, rating, comment, is_hidden, is_published, review_deadline_at, published_at) VALUES (?,?,?,?,?,?,0,0,?,NULL)")
                    ->execute([$bookingId, (int)$b['customer_id'], (int)$b['worker_id'], $role, $rating, $comment !== '' ? $comment : null, $elig['deadline_at']]);
            }

            $rq->execute([$bookingId]);
            $allAfter = $rq->fetchAll(PDO::FETCH_ASSOC);
            if (count($allAfter) >= 2) {
                $this->p->prepare('UPDATE reviews SET is_published = 1, published_at = COALESCE(published_at, NOW()) WHERE booking_id = ? AND is_published = 0')
                    ->execute([$bookingId]);
                self::recalculateWorkerAvgRating($this->p, (int)$b['worker_id']);
                foreach ([(int)$b['customer_id'], (int)$b['worker_id']] as $recipient) {
                    $this->insertNotice($recipient, 'Reviews Published', "Booking #{$bookingId}: Both reviews are now published and visible.", "5c-review-pub:{$bookingId}:{$recipient}");
                }
            }

            $rq->execute([$bookingId]);
            foreach ($rq->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (($row['reviewer_role'] ?? 'customer') === $role) {
                    return $row;
                }
            }
            throw new RuntimeException('Review could not be reloaded.');
        });
    }

    public static function publishExpiredReviews(PDO $p, ?int $bookingId = null): int {
        if (!self::schemaReady($p)) {
            return 0;
        }
        $started = !$p->inTransaction();
        if ($started) {
            $p->beginTransaction();
        }
        try {
            $sql = 'SELECT id, booking_id, worker_id, reviewer_role FROM reviews WHERE is_published = 0 AND review_deadline_at IS NOT NULL AND review_deadline_at <= NOW()';
            $params = [];
            if ($bookingId !== null) {
                $sql .= ' AND booking_id = ?';
                $params[] = $bookingId;
            }
            $sql .= ' FOR UPDATE';
            $q = $p->prepare($sql);
            $q->execute($params);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) {
                if ($started) {
                    $p->commit();
                }
                return 0;
            }
            $ids = array_map(fn($r) => (int)$r['id'], $rows);
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $upd = $p->prepare("UPDATE reviews SET is_published = 1, published_at = COALESCE(published_at, NOW()) WHERE id IN ({$marks}) AND is_published = 0");
            $upd->execute($ids);
            $affectedWorkers = [];
            foreach ($rows as $r) {
                if (($r['reviewer_role'] ?? 'customer') === 'customer') {
                    $affectedWorkers[(int)$r['worker_id']] = true;
                }
            }
            foreach (array_keys($affectedWorkers) as $wId) {
                self::recalculateWorkerAvgRating($p, $wId);
            }
            if ($started) {
                $p->commit();
            }
            return $upd->rowCount();
        } catch (Throwable $e) {
            if ($started && $p->inTransaction()) {
                $p->rollBack();
            }
            throw $e;
        }
    }

    public static function visibleForParticipant(PDO $p, int $bookingId, string $role, int $userId): array {
        if (!self::schemaReady($p)) {
            return ['eligible' => false, 'own' => null, 'counterparty' => null, 'counterparty_submitted' => false, 'can_submit' => false, 'can_edit' => false, 'deadline_at' => null, 'deadline_expired' => false];
        }
        if (!$p->inTransaction()) {
            self::publishExpiredReviews($p, $bookingId);
        }
        $elig = self::eligibilityForBooking($p, $bookingId);
        $q = $p->prepare('SELECT * FROM reviews WHERE booking_id = ?');
        $q->execute([$bookingId]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $own = null;
        $counterparty = null;
        $counterpartySubmitted = false;
        foreach ($rows as $r) {
            if (($r['reviewer_role'] ?? 'customer') === $role) {
                $own = $r;
            } else {
                $counterpartySubmitted = true;
                if ((int)$r['is_published'] === 1) {
                    $counterparty = $r;
                }
            }
        }
        $now = (string)$p->query('SELECT NOW()')->fetchColumn();
        $deadlineExpired = !empty($elig['deadline_at']) && $now >= $elig['deadline_at'];
        $canSubmit = $elig['eligible'] && !$own && !$deadlineExpired;
        $canEdit = $elig['eligible'] && $own && (int)$own['is_published'] === 0 && !$deadlineExpired;
        return [
            'eligible' => $elig['eligible'],
            'reason' => $elig['reason'],
            'deadline_at' => $elig['deadline_at'],
            'deadline_expired' => $deadlineExpired,
            'own' => $own,
            'counterparty' => $counterparty,
            'counterparty_submitted' => $counterpartySubmitted,
            'can_submit' => $canSubmit,
            'can_edit' => $canEdit,
        ];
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
        $q = $this->p->prepare('SELECT id, role, is_active FROM users WHERE id = ? FOR UPDATE');
        $q->execute([$uid]);
        $u = $q->fetch(PDO::FETCH_ASSOC);
        if (!$u || !(bool)$u['is_active'] || !in_array($u['role'], $allowedRoles, true)) {
            throw new DomainException('Unauthorized.', 403);
        }
        return $u;
    }

    private function insertNotice(int $recipientId, string $title, string $message, string $dedupeKey): void {
        $this->p->prepare("INSERT IGNORE INTO notifications(user_id, title, message, type, dedupe_key) VALUES (?,?,?,'review',?)")
            ->execute([$recipientId, $title, $message, $dedupeKey]);
    }
}
