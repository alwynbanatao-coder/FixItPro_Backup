<?php
declare(strict_types=1);

require_once __DIR__ . '/BookingPricing.php';
require_once __DIR__ . '/SpecificQuoteTravelService.php';
require_once __DIR__ . '/../audit.php';

/** Phase 5B: Mutually approved cash settlements for specific-quote bookings. */
final class SpecificQuoteSettlementService {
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
            && (int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_settlements'")->fetchColumn() === 1;
        if ($exists) {
            $ready[$p] = true;
        }
        return $exists;
    }

    public static function latestForBooking(PDO $p, int $bookingId): ?array {
        if ($bookingId <= 0 || !self::schemaReady($p)) {
            return null;
        }
        $q = $p->prepare('SELECT * FROM booking_settlements WHERE booking_id=? ORDER BY id DESC LIMIT 1');
        $q->execute([$bookingId]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function approvedForBooking(PDO $p, int $bookingId): ?array {
        if ($bookingId <= 0 || !self::schemaReady($p)) {
            return null;
        }
        $q = $p->prepare("SELECT * FROM booking_settlements WHERE booking_id=? AND status IN ('approved','admin_resolved') ORDER BY id DESC LIMIT 1");
        $q->execute([$bookingId]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Create the approved full settlement for unchanged completed work.
     * This method is transactional and idempotent; the caller may or may not own
     * the active booking transaction.
     */
    public function ensureFullCompletionSettlement(int $bookingId): ?array {
        if (!self::schemaReady($this->p)) {
            return null;
        }

        $started = !$this->p->inTransaction();
        if ($started) {
            $this->p->beginTransaction();
        }

        try {
            $bq = $this->p->prepare("SELECT b.*, a.completion_status
                FROM bookings b
                LEFT JOIN booking_travel_authorizations a ON a.id = (
                    SELECT id FROM booking_travel_authorizations
                    WHERE booking_id=b.id ORDER BY id DESC LIMIT 1
                )
                WHERE b.id=? FOR UPDATE");
            $bq->execute([$bookingId]);
            $booking = $bq->fetch(PDO::FETCH_ASSOC);
            if (!$booking
                || ($booking['booking_model'] ?? '') !== 'specific_quote'
                || ($booking['status'] ?? '') !== 'completed'
                || empty($booking['accepted_quotation_id'])
                || ($booking['completion_status'] ?? '') !== 'confirmed'
                || (int)($booking['requires_admin_review'] ?? 0) === 1) {
                if ($started) $this->p->commit();
                return null;
            }

            $sq = $this->p->prepare("SELECT * FROM booking_settlements WHERE booking_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $sq->execute([$bookingId]);
            $existing = $sq->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if ($started) $this->p->commit();
                return $existing;
            }

            $pending = $this->p->prepare("SELECT COUNT(*) FROM booking_quotations WHERE booking_id=? AND status='offered'");
            $pending->execute([$bookingId]);
            if ((int)$pending->fetchColumn() > 0) {
                if ($started) $this->p->commit();
                return null;
            }

            $q = $this->p->prepare("SELECT total_amount FROM booking_quotations
                WHERE id=? AND booking_id=? AND status='accepted' FOR UPDATE");
            $q->execute([(int)$booking['accepted_quotation_id'], $bookingId]);
            $quoteTotal = $q->fetchColumn();
            if ($quoteTotal === false) {
                if ($started) $this->p->commit();
                return null;
            }

            $agreed = SpecificQuoteTravelService::agreedServices(
                $this->p,
                $bookingId,
                (int)$booking['accepted_quotation_id']
            );
            if (!$agreed) {
                if ($started) $this->p->commit();
                return null;
            }

            $approvedCents = self::parseCents((string)$quoteTotal, 'Approved quotation total');
            $breakdown = [];
            foreach ($agreed as $service) {
                $status = (string)$service['progress_status'];
                $method = (string)$service['pricing_method'];
                if ($status !== 'completed') {
                    if ($started) $this->p->commit();
                    return null;
                }

                $completedQty = null;
                $approvedQtyMilli = self::quantityMilli(
                    (string)$service['approved_quantity'],
                    (string)$service['quantity_unit']
                );
                if ($method === 'unit_based') {
                    $completedQty = (string)($service['completion_actual_quantity']
                        ?? $service['approved_quantity']);
                    if (self::quantityMilli($completedQty, (string)$service['quantity_unit']) !== $approvedQtyMilli) {
                        if ($started) $this->p->commit();
                        return null;
                    }
                } elseif ($method === 'fixed') {
                    if ($service['completion_completed_scope'] !== null
                        || $service['completion_incomplete_scope'] !== null
                        || $service['completion_fixed_labor_adjustment'] !== null) {
                        if ($started) $this->p->commit();
                        return null;
                    }
                } else {
                    if ($started) $this->p->commit();
                    return null;
                }

                $breakdown[] = [
                    'service_id' => (int)$service['service_id'],
                    'name' => (string)$service['service_name_snapshot'],
                    'progress_status' => $status,
                    'pricing_method' => $method,
                    'approved_quantity' => (string)$service['approved_quantity'],
                    'completed_quantity' => $completedQty,
                    'quantity_unit' => (string)$service['quantity_unit'],
                ];
            }

            $fullBreakdown = $this->fullCompletionBreakdown(
                (int)$booking['accepted_quotation_id'],
                $breakdown
            );
            if ($fullBreakdown['total_cents'] !== $approvedCents) {
                if ($started) $this->p->commit();
                return null;
            }

            $customerId = (int)$booking['customer_id'];
            $workerId = (int)$booking['worker_id'];
            $amount = self::formatCents($approvedCents);
            $now = date('Y-m-d H:i:s');
            $ins = $this->p->prepare("INSERT INTO booking_settlements
                (booking_id, accepted_quotation_id, agreed_quote_total, proposed_settlement_amount,
                 approved_settlement_amount, settlement_type, status, proposed_by_id, proposed_by_role,
                 adjustment_notes, itemized_breakdown_json, customer_decided_by, customer_decided_at,
                 worker_decided_by, worker_decided_at)
                VALUES (?,?,?,?,?,'full','approved',?,?,?,?,?,?,?,?)");
            $ins->execute([
                $bookingId,
                (int)$booking['accepted_quotation_id'],
                $amount,
                $amount,
                $amount,
                $customerId,
                'customer',
                'Automatically established after full independent completion confirmation; no adjustment or dispute remains.',
                json_encode($fullBreakdown['items'], JSON_THROW_ON_ERROR),
                $customerId,
                $now,
                $workerId,
                $now,
            ]);
            $settlementId = (int)$this->p->lastInsertId();

            foreach ([
                $workerId => 'Full Cash Settlement Established',
                $customerId => 'Full Cash Settlement Established',
            ] as $recipientId => $title) {
                $this->insertNotice(
                    $recipientId,
                    $title,
                    "Booking #{$bookingId}: Full completion established an approved cash settlement of PHP {$amount}.",
                    "conditional-settle-full:{$settlementId}:{$recipientId}"
                );
            }

            $q = $this->p->prepare("SELECT * FROM booking_settlements WHERE id=?");
            $q->execute([$settlementId]);
            $result = $q->fetch(PDO::FETCH_ASSOC);
            if ($started) $this->p->commit();
            return $result ?: null;
        } catch (Throwable $e) {
            if ($started && $this->p->inTransaction()) {
                $this->p->rollBack();
            }
            throw $e;
        }
    }

    private function fullCompletionBreakdown(int $quotationId, array $baseBreakdown): array {
        $items = [];
        $totalCents = 0;
        $itemQuery = $this->p->prepare("SELECT item_type, description, quantity, unit_amount,
            unit_label, line_amount, supplied_by
            FROM booking_quotation_items
            WHERE quotation_id=? AND service_id=? ORDER BY id");

        foreach ($baseBreakdown as $line) {
            $serviceId = (int)$line['service_id'];
            $itemQuery->execute([$quotationId, $serviceId]);
            $laborCents = 0;
            $materialCents = 0;
            $materials = [];
            foreach ($itemQuery->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $lineCents = self::parseCents((string)$item['line_amount'], 'Approved quotation line amount');
                if (($item['item_type'] ?? '') === 'labor') {
                    $laborCents += $lineCents;
                } elseif (($item['item_type'] ?? '') === 'material') {
                    $materialCents += $lineCents;
                    $materials[] = [
                        'description' => (string)$item['description'],
                        'quantity' => (string)$item['quantity'],
                        'unit' => $item['unit_label'] === null ? null : (string)$item['unit_label'],
                        'unit_amount' => (string)$item['unit_amount'],
                        'line_amount' => self::formatCents($lineCents),
                        'supplied_by' => (string)$item['supplied_by'],
                    ];
                }
            }
            $serviceTotal = $laborCents + $materialCents;
            $totalCents += $serviceTotal;
            $line['labor_amount'] = self::formatCents($laborCents);
            $line['material_amount'] = self::formatCents($materialCents);
            $line['materials'] = $materials;
            $line['settled_amount'] = self::formatCents($serviceTotal);
            $items[] = $line;
        }
        return ['items' => $items, 'total_cents' => $totalCents];
    }

    public static function parseCents(mixed $raw, string $label, int $minCents = 0, int $maxCents = 9999999999): int {
        if (is_int($raw) || is_float($raw)) {
            $raw = number_format((float)$raw, 2, '.', '');
        }
        if (!is_string($raw)) {
            throw new InvalidArgumentException("{$label} must be a valid decimal amount.");
        }
        $v = trim($raw);
        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $v)) {
            throw new InvalidArgumentException("{$label} must be a non-negative amount with at most 2 decimal places.");
        }
        [$whole, $frac] = array_pad(explode('.', $v, 2), 2, '0');
        $frac = str_pad($frac, 2, '0');
        $cents = ((int)$whole * 100) + (int)$frac;
        if ($cents < $minCents || $cents > $maxCents) {
            throw new InvalidArgumentException("{$label} is out of allowed range.");
        }
        return $cents;
    }

    public static function formatCents(int $cents): string {
        $whole = intdiv($cents, 100);
        $rem = $cents % 100;
        return $whole . '.' . str_pad((string)$rem, 2, '0', STR_PAD_LEFT);
    }

    private static function quantityMilli(mixed $raw, string $unit): int {
        if (!is_string($raw) || !preg_match('/\A(?:0|[1-9]\d{0,6})(?:\.\d{1,3})?\z/D', trim($raw))) {
            throw new DomainException('Recorded completed quantity is invalid.', 409);
        }
        [$whole, $fraction] = array_pad(explode('.', trim($raw), 2), 2, '');
        $fraction = str_pad($fraction, 3, '0');
        if (in_array(mb_strtolower(trim($unit)), ['job', 'visit', 'point', 'fixture', 'item', 'unit'], true) && $fraction !== '000') {
            throw new DomainException('Recorded completed quantity does not match the agreed discrete unit.', 409);
        }
        return ((int)$whole * 1000) + (int)$fraction;
    }

    private function quantityBasedLaborCents(string $quantity, string $unitAmount): int {
        $q = $this->p->prepare('SELECT CAST(ROUND(CAST(? AS DECIMAL(10,3))*CAST(? AS DECIMAL(12,2)),2) AS CHAR)');
        $q->execute([$quantity, $unitAmount]);
        return self::parseCents((string)$q->fetchColumn(), 'Calculated unit-based labor');
    }

    private function partialCompletionBreakdown(int $quotationId, array $agreed): ?array {
        $hasRecordedDetails = false;
        foreach ($agreed as $service) {
            if ($service['completion_actual_quantity'] !== null
                || $service['completion_completed_scope'] !== null
                || $service['completion_incomplete_scope'] !== null
                || $service['completion_fixed_labor_adjustment'] !== null) {
                $hasRecordedDetails = true;
                break;
            }
        }
        if (!$hasRecordedDetails) {
            return null;
        }

        $materialQuery = $this->p->prepare("SELECT description,quantity,unit_label,unit_amount,line_amount,supplied_by
            FROM booking_quotation_items
            WHERE quotation_id=? AND service_id=? AND item_type='material'
            ORDER BY id ASC");
        $breakdown = [];
        $totalCents = 0;
        foreach ($agreed as $service) {
            $serviceId = (int)$service['service_id'];
            $status = (string)$service['progress_status'];
            $method = (string)($service['pricing_method'] ?? '');
            $agreedLabor = self::parseCents((string)$service['agreed_labor_amount'], 'Accepted labor amount');
            $laborCents = 0;
            $actualQuantity = null;
            $approvedMilli = self::quantityMilli((string)$service['approved_quantity'], (string)$service['quantity_unit']);

            if ($method === 'unit_based') {
                if ($status === 'completed') {
                    $actualQuantity = $service['completion_actual_quantity'] === null
                        ? (string)$service['approved_quantity']
                        : (string)$service['completion_actual_quantity'];
                    $actualMilli = self::quantityMilli($actualQuantity, (string)$service['quantity_unit']);
                    if ($actualMilli <= 0 || $actualMilli > $approvedMilli) {
                        throw new DomainException('Recorded completed quantity exceeds the accepted quotation scope.', 409);
                    }
                    $laborCents = $this->quantityBasedLaborCents($actualQuantity, (string)$service['labor_unit_amount']);
                } elseif ($status === 'not_completed') {
                    if ($service['completion_actual_quantity'] !== null
                        && self::quantityMilli((string)$service['completion_actual_quantity'], (string)$service['quantity_unit']) !== 0) {
                        throw new DomainException('An incomplete unit-based service cannot record completed quantity.', 409);
                    }
                } else {
                    throw new DomainException('Service completion state is invalid for settlement.', 409);
                }
            } elseif ($method === 'fixed') {
                if ($status === 'completed') {
                    $isPartial = $service['completion_incomplete_scope'] !== null || $service['completion_fixed_labor_adjustment'] !== null;
                    if ($isPartial) {
                        if (!is_string($service['completion_completed_scope']) || trim($service['completion_completed_scope']) === ''
                            || !is_string($service['completion_incomplete_scope']) || trim($service['completion_incomplete_scope']) === ''
                            || $service['completion_fixed_labor_adjustment'] === null) {
                            throw new DomainException('Fixed-price partial completion requires both scopes and an explicit labor adjustment.', 409);
                        }
                        $laborCents = self::parseCents((string)$service['completion_fixed_labor_adjustment'], 'Fixed labor adjustment');
                        if ($laborCents > $agreedLabor) {
                            throw new DomainException('Fixed labor adjustment exceeds the accepted fixed labor amount.', 409);
                        }
                    } else {
                        $laborCents = $agreedLabor;
                    }
                } elseif ($status !== 'not_completed') {
                    throw new DomainException('Service completion state is invalid for settlement.', 409);
                } elseif ($service['completion_completed_scope'] !== null
                    || $service['completion_incomplete_scope'] !== null
                    || $service['completion_fixed_labor_adjustment'] !== null) {
                    throw new DomainException('A not-completed fixed-price service cannot have a partial labor adjustment.', 409);
                }
            } else {
                throw new DomainException('Accepted quotation pricing method is unavailable for settlement.', 409);
            }

            $materialQuery->execute([$quotationId, $serviceId]);
            $materials = [];
            $materialCents = 0;
            foreach ($materialQuery->fetchAll(PDO::FETCH_ASSOC) as $material) {
                $lineCents = self::parseCents((string)$material['line_amount'], 'Accepted material amount');
                $materialCents += $lineCents;
                $materials[] = [
                    'description' => (string)$material['description'],
                    'quantity' => (string)$material['quantity'],
                    'unit' => $material['unit_label'] === null ? null : (string)$material['unit_label'],
                    'unit_amount' => (string)$material['unit_amount'],
                    'line_amount' => self::formatCents($lineCents),
                    'supplied_by' => (string)$material['supplied_by'],
                ];
            }
            $serviceTotal = $laborCents + $materialCents;
            $totalCents += $serviceTotal;
            $breakdown[] = [
                'service_id' => $serviceId,
                'name' => (string)$service['service_name_snapshot'],
                'progress_status' => $status,
                'pricing_method' => $method,
                'approved_quantity' => (string)$service['approved_quantity'],
                'completed_quantity' => $actualQuantity,
                'quantity_unit' => (string)$service['quantity_unit'],
                'completed_scope' => $service['completion_completed_scope'],
                'incomplete_scope' => $service['completion_incomplete_scope'],
                'fixed_labor_adjustment' => $service['completion_fixed_labor_adjustment'] === null
                    ? null
                    : (string)$service['completion_fixed_labor_adjustment'],
                'labor_amount' => self::formatCents($laborCents),
                'material_amount' => self::formatCents($materialCents),
                'materials' => $materials,
                'settled_amount' => self::formatCents($serviceTotal),
            ];
        }
        return ['items' => $breakdown, 'total_cents' => $totalCents];
    }

    public function proposeSettlement(int $bookingId, mixed $rawAmount, string $settlementType, string $notes, array $itemized = []): array {
        if (!in_array($settlementType, ['full', 'partial', 'disputed_adjustment', 'withdrawal_adjustment'], true)) {
            throw new InvalidArgumentException('Invalid settlement type.');
        }
        $notes = trim($notes);
        if (mb_strlen($notes) < 5 || mb_strlen($notes) > 1000) {
            throw new InvalidArgumentException('Provide settlement adjustment notes (5–1000 characters).');
        }
        $proposedCents = self::parseCents($rawAmount, 'Proposed settlement amount', 0, 9999999999);
        $proposedStr = self::formatCents($proposedCents);

        return $this->atomic(function () use ($bookingId, $proposedCents, $proposedStr, $settlementType, $notes, $itemized): array {
            if (!self::schemaReady($this->p)) {
                throw new DomainException('Settlement workflow is unavailable on this schema.', 409);
            }
            $u = $this->actor(['customer', 'worker']);
            $uid = (int)$u['id'];
            $role = (string)$u['role'];
            $b = $this->lockBooking($bookingId, $role, $uid);
            if (!in_array(($b['status'] ?? ''), ['completed', 'in_progress', 'cancelled'], true) || empty($b['accepted_quotation_id'])) {
                throw new DomainException('Settlement proposals require an accepted quotation and active, completed, or withdrawn work.', 409);
            }
            $qQuote = $this->p->prepare('SELECT total_amount FROM booking_quotations WHERE id=? AND booking_id=? FOR UPDATE');
            $qQuote->execute([(int)$b['accepted_quotation_id'], $bookingId]);
            $quoteTotal = $qQuote->fetchColumn();
            if ($quoteTotal === false) {
                throw new DomainException('Accepted quotation snapshot not found.', 404);
            }
            $quoteCents = self::parseCents((string)$quoteTotal, 'Agreed quotation total');

            $existingStmt = $this->p->prepare('SELECT * FROM booking_settlements WHERE booking_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $existingStmt->execute([$bookingId]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if (in_array($existing['status'], ['approved', 'admin_resolved'], true)) {
                    throw new DomainException('A finalized settlement already exists for this booking.', 409);
                }
                if ($existing['status'] === 'proposed') {
                    throw new DomainException('An active settlement proposal is already awaiting counterparty decision.', 409);
                }
                if ($existing['status'] === 'disputed') {
                    throw new DomainException('This settlement is disputed and requires administrator review.', 409);
                }
            }

            // Enforce Phase 4D / 5B rule: full settlement requires ALL agreed services to be completed!
            $agreed = SpecificQuoteTravelService::agreedServices($this->p, $bookingId, (int)$b['accepted_quotation_id']);
            $allCompleted = ($b['status'] === 'completed') && !empty($agreed);
            foreach ($agreed as $svc) {
                if (($svc['progress_status'] ?? '') !== 'completed') {
                    $allCompleted = false;
                    break;
                }
                if (($svc['pricing_method'] ?? '') === 'unit_based' && $svc['completion_actual_quantity'] !== null
                    && self::quantityMilli((string)$svc['completion_actual_quantity'], (string)$svc['quantity_unit'])
                        !== self::quantityMilli((string)$svc['approved_quantity'], (string)$svc['quantity_unit'])) {
                    $allCompleted = false;
                    break;
                }
                if (($svc['pricing_method'] ?? '') === 'fixed'
                    && (($svc['completion_incomplete_scope'] !== null && trim((string)$svc['completion_incomplete_scope']) !== '')
                        || ($svc['completion_fixed_labor_adjustment'] !== null
                            && self::parseCents((string)$svc['completion_fixed_labor_adjustment'], 'Fixed labor adjustment')
                                !== self::parseCents((string)$svc['agreed_labor_amount'], 'Accepted fixed labor amount')))) {
                    $allCompleted = false;
                    break;
                }
            }
            if ($settlementType === 'full' && (!$allCompleted || $proposedCents !== $quoteCents)) {
                throw new DomainException('Full settlement requires all agreed services to be completed and must match the accepted quotation total.', 409);
            }

            // Validate itemized breakdown if supplied; otherwise build default breakdown from agreed services.
            $agreedIds = array_map(fn($r) => (int)$r['service_id'], $agreed);
            $breakdown = [];
            $partialBreakdown = $settlementType === 'partial'
                ? $this->partialCompletionBreakdown((int)$b['accepted_quotation_id'], $agreed)
                : null;
            if ($partialBreakdown !== null) {
                if ($itemized !== []) {
                    throw new InvalidArgumentException('Recorded partial-completion details generate the authoritative settlement breakdown.');
                }
                if ($partialBreakdown['total_cents'] !== $proposedCents) {
                    throw new InvalidArgumentException('Proposed settlement must match the accepted unit-rate labor adjustment and separately itemized materials. Calculated amount: PHP ' . self::formatCents($partialBreakdown['total_cents']) . '.');
                }
                $breakdown = $partialBreakdown['items'];
            } elseif ($itemized !== []) {
                $sumCents = 0;
                foreach ($itemized as $row) {
                    if (!is_array($row)) {
                        throw new InvalidArgumentException('Invalid itemized settlement entry.');
                    }
                    $sid = (int)($row['service_id'] ?? 0);
                    if (!in_array($sid, $agreedIds, true)) {
                        throw new InvalidArgumentException('Settlement items may only reference agreed quotation services.');
                    }
                    $sCents = self::parseCents($row['settled_amount'] ?? '0.00', 'Service settled amount', 0, 9999999999);
                    $sumCents += $sCents;
                    $breakdown[] = [
                        'service_id' => $sid,
                        'settled_amount' => self::formatCents($sCents),
                        'note' => trim((string)($row['note'] ?? '')),
                    ];
                }
                if ($sumCents !== $proposedCents) {
                    throw new InvalidArgumentException('Itemized settlement amounts must sum exactly to the proposed settlement total.');
                }
            } else {
                $breakdown = array_map(fn($s) => [
                    'service_id' => (int)$s['service_id'],
                    'name' => (string)$s['service_name_snapshot'],
                    'progress_status' => (string)$s['progress_status'],
                ], $agreed);
            }

            $custBy = $role === 'customer' ? $uid : null;
            $custAt = $role === 'customer' ? date('Y-m-d H:i:s') : null;
            $workBy = $role === 'worker' ? $uid : null;
            $workAt = $role === 'worker' ? date('Y-m-d H:i:s') : null;

            $ins = $this->p->prepare("INSERT INTO booking_settlements
                (booking_id, accepted_quotation_id, agreed_quote_total, proposed_settlement_amount, settlement_type, status, proposed_by_id, proposed_by_role, adjustment_notes, itemized_breakdown_json, customer_decided_by, customer_decided_at, worker_decided_by, worker_decided_at)
                VALUES (?,?,?,?,?,'proposed',?,?,?,?,?,?,?,?)");
            $ins->execute([
                $bookingId,
                (int)$b['accepted_quotation_id'],
                (string)$quoteTotal,
                $proposedStr,
                $settlementType,
                $uid,
                $role,
                $notes,
                json_encode($breakdown, JSON_THROW_ON_ERROR),
                $custBy,
                $custAt,
                $workBy,
                $workAt,
            ]);
            $sid = (int)$this->p->lastInsertId();
            $counterparty = $role === 'worker' ? (int)$b['customer_id'] : (int)$b['worker_id'];
            $this->insertNotice($counterparty, 'Cash Settlement Proposed', "Booking #{$bookingId}: A {$settlementType} cash settlement of PHP {$proposedStr} was proposed for your review.", "5b-settle-prop:{$sid}:{$counterparty}");

            $q = $this->p->prepare('SELECT * FROM booking_settlements WHERE id=?');
            $q->execute([$sid]);
            return $q->fetch(PDO::FETCH_ASSOC);
        });
    }

    public function approveSettlement(int $settlementId): array {
        return $this->atomic(function () use ($settlementId): array {
            $u = $this->actor(['customer', 'worker']);
            $uid = (int)$u['id'];
            $role = (string)$u['role'];
            $q = $this->p->prepare('SELECT * FROM booking_settlements WHERE id=? FOR UPDATE');
            $q->execute([$settlementId]);
            $s = $q->fetch(PDO::FETCH_ASSOC);
            if (!$s) {
                throw new DomainException('Settlement proposal not found.', 404);
            }
            $b = $this->lockBooking((int)$s['booking_id'], $role, $uid);
            if ($s['status'] === 'approved') {
                if ((int)($role === 'customer' ? $s['customer_decided_by'] : $s['worker_decided_by']) === $uid) {
                    return $s;
                }
                throw new DomainException('This settlement is already approved.', 409);
            }
            if ($s['status'] !== 'proposed') {
                throw new DomainException('Only a proposed settlement can be approved.', 409);
            }
            if ($s['proposed_by_role'] === $role) {
                throw new DomainException('The counterparty must independently approve this settlement proposal.', 403);
            }
            if ($role === 'customer') {
                $this->p->prepare("UPDATE booking_settlements SET status='approved', approved_settlement_amount=proposed_settlement_amount, customer_decided_by=?, customer_decided_at=NOW() WHERE id=? AND status='proposed'")
                    ->execute([$uid, $settlementId]);
            } else {
                $this->p->prepare("UPDATE booking_settlements SET status='approved', approved_settlement_amount=proposed_settlement_amount, worker_decided_by=?, worker_decided_at=NOW() WHERE id=? AND status='proposed'")
                    ->execute([$uid, $settlementId]);
            }
            $counterparty = $role === 'worker' ? (int)$b['customer_id'] : (int)$b['worker_id'];
            $this->insertNotice($counterparty, 'Cash Settlement Approved', "Booking #{$s['booking_id']}: Cash settlement of PHP {$s['proposed_settlement_amount']} was mutually approved.", "5b-settle-app:{$settlementId}:{$counterparty}");
            $q->execute([$settlementId]);
            return $q->fetch(PDO::FETCH_ASSOC);
        });
    }

    public function rejectOrDisputeSettlement(int $settlementId, string $mode, string $reason): array {
        if (!in_array($mode, ['rejected', 'disputed'], true)) {
            throw new InvalidArgumentException('Invalid settlement response.');
        }
        $reason = trim($reason);
        $minLen = $mode === 'disputed' ? 10 : 5;
        if (mb_strlen($reason) < $minLen || mb_strlen($reason) > 1000) {
            throw new InvalidArgumentException("Provide a reason ({$minLen}–1000 characters).");
        }
        return $this->atomic(function () use ($settlementId, $mode, $reason): array {
            $u = $this->actor(['customer', 'worker']);
            $uid = (int)$u['id'];
            $role = (string)$u['role'];
            $q = $this->p->prepare('SELECT * FROM booking_settlements WHERE id=? FOR UPDATE');
            $q->execute([$settlementId]);
            $s = $q->fetch(PDO::FETCH_ASSOC);
            if (!$s) {
                throw new DomainException('Settlement proposal not found.', 404);
            }
            $b = $this->lockBooking((int)$s['booking_id'], $role, $uid);
            if ($s['status'] !== 'proposed') {
                throw new DomainException('This settlement proposal is no longer pending.', 409);
            }
            if ($s['proposed_by_role'] === $role) {
                throw new DomainException('Only the counterparty can reject or dispute this proposal.', 403);
            }
            if ($mode === 'disputed') {
                $this->p->prepare("UPDATE booking_settlements SET status='disputed', dispute_reason=?, disputed_at=NOW() WHERE id=? AND status='proposed'")
                    ->execute([$reason, $settlementId]);
                $this->p->prepare('UPDATE bookings SET requires_admin_review=1, updated_at=NOW() WHERE id=?')->execute([(int)$s['booking_id']]);
                $this->notifyAdmins('Specific-Quote Settlement Disputed', "Booking #{$s['booking_id']}: Settlement #{$settlementId} disputed: {$reason}", "5b-settle-disp:{$settlementId}:admin");
            } else {
                $this->p->prepare("UPDATE booking_settlements SET status='rejected', dispute_reason=? WHERE id=? AND status='proposed'")
                    ->execute([$reason, $settlementId]);
            }
            $counterparty = $role === 'worker' ? (int)$b['customer_id'] : (int)$b['worker_id'];
            $this->insertNotice($counterparty, 'Cash Settlement ' . ucfirst($mode), "Booking #{$s['booking_id']}: Settlement #{$settlementId} was {$mode}: {$reason}", "5b-settle-{$mode}:{$settlementId}:{$counterparty}");
            $q->execute([$settlementId]);
            return $q->fetch(PDO::FETCH_ASSOC);
        });
    }

    public function adminResolveSettlement(int $settlementId, mixed $rawApprovedAmount, string $adminNotes, string $decision = 'resolved'): array {
        $adminNotes = trim($adminNotes);
        if (mb_strlen($adminNotes) < 5 || mb_strlen($adminNotes) > 1000) {
            throw new InvalidArgumentException('Provide administrator settlement notes (5–1000 characters).');
        }
        if (!in_array($decision, ['upheld', 'not_upheld', 'resolved', 'dismissed'], true)) {
            throw new InvalidArgumentException('Choose a valid settlement outcome.');
        }
        $approvedCents = self::parseCents($rawApprovedAmount, 'Approved settlement amount', 0, 9999999999);
        $approvedStr = self::formatCents($approvedCents);

        return $this->atomic(function () use ($settlementId, $approvedStr, $adminNotes, $decision): array {
            $admin = $this->actor(['admin']);
            $adminId = (int)$admin['id'];
            $q = $this->p->prepare('SELECT * FROM booking_settlements WHERE id=? FOR UPDATE');
            $q->execute([$settlementId]);
            $s = $q->fetch(PDO::FETCH_ASSOC);
            if (!$s) {
                throw new DomainException('Settlement record not found.', 404);
            }
            if (!in_array($s['status'], ['proposed', 'disputed'], true)) {
                throw new DomainException('This settlement has already been finalized.', 409);
            }
            $b = $this->lockBooking((int)$s['booking_id'], 'admin', $adminId);
            $this->p->prepare("UPDATE booking_settlements SET status='admin_resolved', approved_settlement_amount=?, admin_id=?, admin_notes=?, admin_resolved_at=NOW() WHERE id=?")
                ->execute([$approvedStr, $adminId, $adminNotes, $settlementId]);
            recordAdminAudit(
                $this->p,
                $adminId,
                'settlement.admin_resolved',
                'booking_settlement',
                $settlementId,
                $adminNotes,
                ['status' => $s['status']],
                ['status' => 'admin_resolved', 'resolution_outcome' => $decision, 'approved_settlement_amount' => $approvedStr]
            );
            foreach ([(int)$b['customer_id'], (int)$b['worker_id']] as $recipient) {
                $this->insertNotice($recipient, 'Settlement Resolved by Admin', "Booking #{$s['booking_id']}: Approved cash settlement set to PHP {$approvedStr}. Notes: {$adminNotes}", "5b-settle-adm:{$settlementId}:{$recipient}");
            }
            $q->execute([$settlementId]);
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

    private function notifyAdmins(string $title, string $message, string $dedupePrefix): void {
        $admins = $this->p->query("SELECT id FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($admins as $adminId) {
            $this->insertNotice((int)$adminId, $title, $message, $dedupePrefix . ':' . (int)$adminId);
        }
    }

    private function insertNotice(int $recipientId, string $title, string $message, string $dedupeKey): void {
        $this->p->prepare("INSERT IGNORE INTO notifications(user_id, title, message, type, dedupe_key) VALUES (?,?,?,'booking',?)")
            ->execute([$recipientId, $title, $message, $dedupeKey]);
    }
}
