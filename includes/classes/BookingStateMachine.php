<?php

final class BookingStateMachineException extends DomainException {
    public string $publicMessage;
    public int $httpStatus;
    public ?string $currentStatus;

    public function __construct(string $message, int $httpStatus, ?string $currentStatus = null) {
        parent::__construct($message);
        $this->publicMessage = $message;
        $this->httpStatus = $httpStatus;
        $this->currentStatus = $currentStatus;
    }
}

final class BookingStateMachine {
    public const TRANSITIONS = [
        'pending' => ['accepted', 'cancelled', 'expired', 'declined', 'unavailable_conflict', 'reschedule_requested'],
        'reschedule_requested' => ['accepted', 'pending', 'overdue', 'cancelled'],
        'accepted' => ['reschedule_requested', 'arrived', 'cancelled'],
        'arrived' => ['in_progress', 'cancelled'],
        'in_progress' => ['completed', 'ended_early', 'cancelled'],
        'ended_early' => [],
        'completed' => [],
        'cancelled' => [],
        'expired' => [],
        'declined' => [],
        'unavailable_conflict' => [],
        'overdue' => ['cancelled'],
    ];

    private const ACTIONS = [
        'accept' => ['from' => ['pending'], 'to' => ['accepted'], 'roles' => ['worker']],
        'decline' => ['from' => ['pending'], 'to' => ['declined'], 'roles' => ['worker']],
        'reject' => ['from' => ['pending'], 'to' => ['declined'], 'roles' => ['worker']],
        'expire_pending' => ['from' => ['pending'], 'to' => ['expired', 'cancelled'], 'roles' => ['system']],
        'cancel' => [
            'from' => ['pending', 'accepted', 'reschedule_requested', 'arrived', 'in_progress', 'overdue'],
            'to' => ['cancelled'],
            'roles' => ['customer', 'worker', 'admin'],
        ],
        'reschedule' => ['from' => ['accepted'], 'to' => ['reschedule_requested'], 'roles' => ['customer', 'worker']],
        'accept_reschedule' => ['from' => ['reschedule_requested'], 'to' => ['accepted', 'overdue'], 'roles' => ['customer', 'worker']],
        'reject_reschedule' => ['from' => ['reschedule_requested'], 'to' => ['accepted', 'overdue'], 'roles' => ['customer', 'worker']],
        'start_travel' => ['from' => ['accepted'], 'to' => ['accepted'], 'roles' => ['worker']],
        'mark_arrived' => ['from' => ['accepted'], 'to' => ['arrived'], 'roles' => ['worker']],
        'approve_manual_arrival' => ['from' => ['accepted', 'arrived'], 'to' => ['arrived'], 'roles' => ['customer']],
        'start' => ['from' => ['arrived'], 'to' => ['in_progress'], 'roles' => ['worker']],
        'complete' => ['from' => ['in_progress'], 'to' => ['completed'], 'roles' => ['worker', 'admin']],
    ];

    private PDO $pdo;
    private int $actorId;
    private string $actorRole;

    public function __construct(PDO $pdo, int $actorId, string $actorRole) {
        $this->pdo = $pdo;
        $this->actorId = $actorId;
        $this->actorRole = $actorRole;
    }

    public static function canTransition(string $from, string $to): bool {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function allows(string $action, string $from, string $role): bool {
        $rule = self::ACTIONS[$action] ?? null;
        if (!$rule || !in_array($role, $rule['roles'], true) || !in_array($from, $rule['from'], true)) {
            return false;
        }
        foreach ($rule['to'] as $to) {
            if ($to === $from || self::canTransition($from, $to)) {
                return true;
            }
        }
        return false;
    }

    public static function supports(string $action): bool {
        return isset(self::ACTIONS[$action]);
    }

    public static function expiryStatus(PDO $pdo): string {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') return 'expired';
        $query = $pdo->prepare("
            SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='status'
        ");
        $query->execute();
        $columnType = $query->fetchColumn();
        return is_string($columnType) && str_contains($columnType, "'expired'") ? 'expired' : 'cancelled';
    }

    /**
     * Route legacy lifecycle actions through one role/state policy while
     * retaining BookingService's transactional validation and side effects.
     */
    public function transition(int $bookingId, string $action, array $input = [], array $files = []): string {
        if ($bookingId < 1 || !self::supports($action)) {
            throw new InvalidArgumentException('Invalid booking transition request.');
        }

        require_once __DIR__ . '/BookingService.php';
        $stmt = $this->pdo->prepare('SELECT * FROM bookings WHERE id=?');
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            throw new BookingStateMachineException('Booking not found.', 404);
        }
        assertLegacyBookingModel($booking);

        $retiredLegacyActions = [
            'accept', 'decline', 'reject', 'reschedule', 'accept_reschedule',
            'reject_reschedule', 'start_travel', 'mark_arrived',
            'approve_manual_arrival', 'start',
        ];
        if (($booking['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly'
            && (in_array($action, $retiredLegacyActions, true)
                || ($action === 'complete' && $this->actorRole === 'worker'))) {
            throw new BookingStateMachineException(
                'Legacy hourly operational lifecycle actions are retired. Historical records remain available for review.',
                410
            );
        }

        $normalizedAction = $action === 'reject' ? 'decline' : $action;
        if ($this->actorRole === 'customer' && (int)$booking['customer_id'] !== $this->actorId) {
            throw new BookingStateMachineException('Not your booking.', 403);
        }
        if ($this->actorRole === 'worker' && (int)$booking['worker_id'] !== $this->actorId) {
            throw new BookingStateMachineException('Not your booking.', 403);
        }

        $rule = self::ACTIONS[$action];
        if (!in_array($this->actorRole, $rule['roles'], true)) {
            throw new BookingStateMachineException('This action is not permitted for your role.', 403);
        }

        $currentStatus = (string)$booking['status'];
        if (!in_array($currentStatus, $rule['from'], true)) {
            if (in_array($action, ['accept', 'decline', 'reject'], true)) {
                throw new BookingStateMachineException(
                    'Booking is no longer pending (current status: ' . $currentStatus . ').',
                    409,
                    $currentStatus
                );
            }
            throw new BookingStateMachineException(
                "This action is not permitted for the booking's current status.",
                409,
                $currentStatus
            );
        }

        if (in_array($action, ['accept', 'decline', 'reject'], true)
            && AppointmentValidator::isPendingRequestExpired($booking)) {
            throw new BookingStateMachineException(
                'This booking request has expired. Refresh your request list.',
                409
            );
        }

        if ($action === 'expire_pending') {
            if (!AppointmentValidator::isPendingSlaExpired($booking)) {
                throw new BookingStateMachineException('The booking response window has not expired.', 409);
            }
        }

        $service = new BookingService($this->pdo, $this->actorId, $this->actorRole);
        return match ($normalizedAction) {
            'accept' => $service->accept($booking, $input),
            'decline' => $service->decline($booking, self::text($input, 'reason')),
            'expire_pending' => $service->expirePendingRequest($bookingId),
            'cancel' => $service->cancel(
                $booking,
                self::text($input, 'reason'),
                isset($input['case_request_key']) && is_string($input['case_request_key']) ? $input['case_request_key'] : ''
            ),
            'reschedule' => $service->reschedule($booking, self::proposedTime($input), $input),
            'accept_reschedule' => $service->acceptReschedule($booking),
            'reject_reschedule' => $service->rejectReschedule($booking),
            'start_travel' => $service->startTravel($bookingId),
            'mark_arrived' => $service->arrived($booking),
            'approve_manual_arrival' => $service->resolveManualArrival(
                $bookingId,
                self::nonNegativeInteger($input, 'request_id'),
                true,
                self::text($input, 'resolution_reason')
            ),
            'start' => $service->start($booking),
            'complete' => $service->complete($booking, isset($files['proof_image']) && is_array($files['proof_image']) ? $files['proof_image'] : null),
        };
    }

    private static function text(array $input, string $field): string {
        $value = $input[$field] ?? '';
        if (!is_string($value)) {
            throw new InvalidArgumentException('Invalid booking request fields.');
        }
        return $value;
    }

    private static function proposedTime(array $input): string {
        $time = '';
        if (is_string($input['date'] ?? null) && is_string($input['slot'] ?? null)
            && in_array($input['slot'], AppointmentValidator::STANDARD_SLOTS, true)) {
            $time = $input['date'] . ' ' . $input['slot'] . ':00';
        } else {
            $time = $input['time'] ?? '';
        }
        if (is_string($time) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $time)) {
            $time = str_replace('T', ' ', $time) . ':00';
        }
        if (!is_string($time)) {
            throw new InvalidArgumentException('Choose a valid replacement appointment time.');
        }
        return $time;
    }

    private static function nonNegativeInteger(array $input, string $field): int {
        $value = $input[$field] ?? null;
        $validated = is_string($value) || is_int($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]])
            : false;
        if ($validated === false) {
            throw new InvalidArgumentException('Invalid booking request fields.');
        }
        return (int)$validated;
    }
}
