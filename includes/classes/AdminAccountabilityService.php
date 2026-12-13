<?php
declare(strict_types=1);

require_once __DIR__ . '/SpecificQuoteAccountabilityService.php';
require_once __DIR__ . '/SpecificQuoteSettlementService.php';
require_once __DIR__ . '/SpecificQuoteTravelService.php';
require_once __DIR__ . '/BookingService.php';
require_once __DIR__ . '/SpecificQuoteReviewService.php';
require_once __DIR__ . '/../audit.php';
require_once __DIR__ . '/../admin_enforcement.php';

final class AdminAccountabilityService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function resolveCase(string $sourceTable, int $sourceId, string $decision, string $notes, mixed $approvedAmount = null): void
    {
        if ($sourceId <= 0 || !in_array($decision, ['upheld', 'not_upheld', 'resolved', 'dismissed'], true)) {
            throw new InvalidArgumentException('Choose a valid incident outcome.');
        }
        $notes = trim($notes);
        if (mb_strlen($notes) < 5 || mb_strlen($notes) > 1000) {
            throw new InvalidArgumentException('Resolution notes must be 5–1,000 characters.');
        }
        if ($sourceTable === 'booking_travel_authorizations' && mb_strlen($notes) < 10) {
            throw new InvalidArgumentException('Completion-dispute notes must be at least 10 characters.');
        }

        switch ($sourceTable) {
            case 'complaints':
                $this->resolveComplaint($sourceId, $decision, $notes);
                return;
            case 'review_reports':
                $this->resolveReviewReport($sourceId, $decision, $notes);
                return;
            case 'booking_accountability_incidents':
                $mappedDecision = match ($decision) {
                    'upheld' => 'confirmed_qualifying',
                    'not_upheld', 'resolved' => 'justified_excluded',
                    'dismissed' => 'dismissed',
                };
                (new SpecificQuoteAccountabilityService($this->pdo))->resolveIncident($sourceId, $mappedDecision, $notes);
                return;
            case 'booking_settlements':
                if (!SpecificQuoteSettlementService::schemaReady($this->pdo)) {
                    throw new DomainException('Settlement dispute review is unavailable.');
                }
                (new SpecificQuoteSettlementService($this->pdo))->adminResolveSettlement(
                    $sourceId,
                    $approvedAmount,
                    $notes,
                    $decision
                );
                return;
            case 'booking_travel_authorizations':
                $stmt = $this->pdo->prepare(
                    "SELECT booking_id FROM booking_travel_authorizations
                     WHERE id=? AND completion_status='disputed'"
                );
                $stmt->execute([$sourceId]);
                $bookingId = (int)$stmt->fetchColumn();
                if ($bookingId <= 0) {
                    throw new DomainException('This completion dispute has already been resolved or was not found.');
                }
                (new SpecificQuoteTravelService($this->pdo))->resolveCompletionDispute($bookingId, $notes, $decision);
                return;
            default:
                throw new DomainException('This incident source does not support direct resolution.');
        }
    }

    public function resolveCancellationCase(int $caseId, string $decision, string $notes): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT booking_id, case_type FROM booking_cancellation_cases
             WHERE id=? AND state='pending_admin'"
        );
        $stmt->execute([$caseId]);
        $case = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$case) {
            throw new DomainException('This cancellation case is no longer awaiting administrator review.');
        }
        $allowed = $case['case_type'] === 'early_termination' ? ['ended_early'] : ['cancelled', 'rejected'];
        if (!in_array($decision, $allowed, true)) {
            throw new InvalidArgumentException('Choose a valid cancellation-case outcome.');
        }
        $notes = trim($notes);
        if (mb_strlen($notes) < 5 || mb_strlen($notes) > 1000) {
            throw new InvalidArgumentException('Resolution notes must be 5–1,000 characters.');
        }
        (new BookingService($this->pdo, (int)($_SESSION['user_id'] ?? 0), ROLE_ADMIN))->changeCancellation(
            (int)$case['booking_id'],
            'resolve_cancellation',
            [
                'case_id' => $caseId,
                'case_request_key' => bin2hex(random_bytes(16)),
                'decision' => $decision,
                'reason' => $notes,
            ]
        );
    }

    private function resolveComplaint(int $complaintId, string $decision, string $notes): void
    {
        $transitions = [
            'open' => ['upheld', 'not_upheld', 'resolved', 'dismissed'],
            'under_review' => ['upheld', 'not_upheld', 'resolved', 'dismissed'],
        ];
        $pdo = $this->pdo;
        $adminId = (int)($_SESSION['user_id'] ?? 0);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT status, against_id, complainant_id, booking_id, dispute_scope, complaint_type,
                    admin_notes, resolved_by, resolved_at, resolution_notes
                 FROM complaints WHERE id=? FOR UPDATE'
            );
            $stmt->execute([$complaintId]);
            $before = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new DomainException('Complaint not found.');
            }
            if (!in_array($decision, $transitions[$before['status']] ?? [], true)) {
                throw new DomainException('This complaint has already reached a final outcome.');
            }
            $pdo->prepare(
                'UPDATE complaints SET status=?, admin_notes=?, resolved_by=?, resolved_at=NOW(),
                    resolution_notes=?, updated_at=NOW() WHERE id=?'
            )->execute([$decision, $notes, $adminId, $notes, $complaintId]);
            $afterStmt = $pdo->prepare(
                'SELECT status, resolved_by, resolved_at, resolution_notes FROM complaints WHERE id=?'
            );
            $afterStmt->execute([$complaintId]);
            recordAdminAudit(
                $pdo,
                $adminId,
                'complaint.' . $decision,
                'complaint',
                $complaintId,
                $notes,
                ['status' => $before['status'], 'admin_notes' => $before['admin_notes'], 'resolved_by' => $before['resolved_by'], 'resolved_at' => $before['resolved_at'], 'resolution_notes' => $before['resolution_notes']],
                $afterStmt->fetch(PDO::FETCH_ASSOC)
            );
            $isGeneralComplaint = ($before['dispute_scope'] ?? 'general') === 'general'
                && ($before['complaint_type'] ?? '') !== 'cash_discrepancy';
            $subjectStmt = $pdo->prepare('SELECT id, role FROM users WHERE id=?');
            $subjectStmt->execute([(int)$before['against_id']]);
            $subject = $subjectStmt->fetch(PDO::FETCH_ASSOC);
            if ($decision === 'upheld' && $isGeneralComplaint && $subject && $subject['role'] === 'customer') {
                $countStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM complaints WHERE against_id=? AND status='upheld'
                     AND dispute_scope='general' AND complaint_type<>'cash_discrepancy'"
                );
                $countStmt->execute([(int)$subject['id']]);
                $upheldCount = (int)$countStmt->fetchColumn();
                if ($upheldCount >= 3) {
                    $days = defined('CUSTOMER_DISPUTE_RESTRICTION_DAYS') ? (int)CUSTOMER_DISPUTE_RESTRICTION_DAYS : 30;
                    $beforeRestriction = $pdo->prepare('SELECT booking_restricted_until FROM users WHERE id=? FOR UPDATE');
                    $beforeRestriction->execute([(int)$subject['id']]);
                    $oldUntil = $beforeRestriction->fetchColumn();
                    $pdo->prepare('UPDATE users SET booking_restricted_until=DATE_ADD(NOW(), INTERVAL ? DAY) WHERE id=?')
                        ->execute([$days, (int)$subject['id']]);
                    $afterRestriction = $pdo->prepare('SELECT booking_restricted_until FROM users WHERE id=?');
                    $afterRestriction->execute([(int)$subject['id']]);
                    $newUntil = $afterRestriction->fetchColumn();
                    recordAdminAudit(
                        $pdo,
                        $adminId,
                        'user.restrict_booking',
                        'user',
                        (int)$subject['id'],
                        "Automatic {$days}-day booking restriction triggered by {$upheldCount} upheld dispute reports.",
                        ['booking_restricted_until' => $oldUntil],
                        ['booking_restricted_until' => $newUntil, 'upheld_complaint_count' => $upheldCount, 'complaint_id' => $complaintId]
                    );
                }
            }
            $notifyStmt = $pdo->prepare(
                "INSERT INTO notifications(user_id,title,message,type,dedupe_key)
                 VALUES (?,?,?,'complaint',?) ON DUPLICATE KEY UPDATE id=id"
            );
            foreach (array_unique([(int)$before['complainant_id'], (int)$before['against_id']]) as $participantId) {
                $notifyStmt->execute([
                    $participantId,
                    'Complaint case updated',
                    "An administrator updated Complaint #{$complaintId} to {$decision}. Sign in to review the case status.",
                    "complaint:{$complaintId}:admin:{$decision}:{$participantId}",
                ]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function resolveReviewReport(int $reportId, string $decision, string $notes): void
    {
        $pdo = $this->pdo;
        $adminId = (int)($_SESSION['user_id'] ?? 0);
        $pdo->beginTransaction();
        try {
            $lookup = $pdo->prepare('SELECT review_id FROM review_reports WHERE id=?');
            $lookup->execute([$reportId]);
            $reviewId = (int)$lookup->fetchColumn();
            if ($reviewId <= 0) {
                throw new DomainException('This review report no longer exists.');
            }

            $reviewStmt = $pdo->prepare(
                'SELECT id, worker_id, customer_id, reviewer_role, is_hidden, rating FROM reviews WHERE id=? FOR UPDATE'
            );
            $reviewStmt->execute([$reviewId]);
            $review = $reviewStmt->fetch(PDO::FETCH_ASSOC);
            if (!$review) {
                throw new DomainException('The review linked to this report no longer exists.');
            }

            $stmt = $pdo->prepare(
                'SELECT id, review_id, reported_by, status, resolved_by, resolved_at, resolution_notes
                 FROM review_reports WHERE id=? FOR UPDATE'
            );
            $stmt->execute([$reportId]);
            $report = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$report || $report['status'] !== 'pending' || (int)$report['review_id'] !== $reviewId) {
                throw new DomainException('This review report has already been resolved.');
            }

            $reportIds = [$report];
            if ($decision === 'upheld') {
                $pendingStmt = $pdo->prepare(
                    "SELECT id, reported_by, status, resolved_by, resolved_at, resolution_notes
                     FROM review_reports WHERE review_id=? AND status='pending' FOR UPDATE"
                );
                $pendingStmt->execute([(int)$report['review_id']]);
                $reportIds = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);
                $pdo->prepare('UPDATE reviews SET is_hidden=1 WHERE id=?')->execute([(int)$review['id']]);
                if ($review['reviewer_role'] === 'customer') {
                    SpecificQuoteReviewService::recalculateWorkerAvgRating($pdo, (int)$review['worker_id']);
                }
                recordAdminAudit(
                    $pdo,
                    $adminId,
                    'review.hidden',
                    'review',
                    (int)$review['id'],
                    $notes,
                    ['is_hidden' => (int)$review['is_hidden'], 'rating' => (int)$review['rating']],
                    ['is_hidden' => 1]
                );
            }

            $update = $pdo->prepare(
                'UPDATE review_reports SET status=?, resolved_by=?, resolved_at=NOW(), resolution_notes=?
                 WHERE id=? AND status=?'
            );
            $afterStmt = $pdo->prepare(
                'SELECT status, resolved_by, resolved_at, resolution_notes FROM review_reports WHERE id=?'
            );
            foreach ($reportIds as $row) {
                $rowId = (int)$row['id'];
                $outcome = $rowId === $reportId ? $decision : 'removed';
                $update->execute([$outcome, $adminId, $notes, $rowId, 'pending']);
                if ($update->rowCount() !== 1) {
                    throw new DomainException('A review report changed while this action was being saved.');
                }
                $afterStmt->execute([$rowId]);
                recordAdminAudit(
                    $pdo,
                    $adminId,
                    'review_report.' . $outcome,
                    'review_report',
                    $rowId,
                    $notes,
                    ['status' => $row['status'], 'resolved_by' => $row['resolved_by'], 'resolved_at' => $row['resolved_at'], 'resolution_notes' => $row['resolution_notes']],
                    $afterStmt->fetch(PDO::FETCH_ASSOC)
                );
                if ((int)$row['reported_by'] > 0) {
                    adminEnforcementNotify(
                        $pdo,
                        (int)$row['reported_by'],
                        $outcome === 'upheld' || $outcome === 'removed' ? 'Reported review removed' : 'Review report resolved',
                        "An administrator resolved Review Report #{$rowId} as {$outcome}.",
                        'complaint',
                        "accountability-review-report:{$rowId}:{$outcome}"
                    );
                }
            }
            $reviewAuthorId = (int)($review['reviewer_role'] === 'worker' ? $review['worker_id'] : $review['customer_id']);
            adminEnforcementNotify(
                $pdo,
                $reviewAuthorId,
                'Review report resolved',
                "An administrator resolved a report about your review as {$decision}.",
                'complaint',
                "accountability-review-outcome:{$reportId}:{$reviewAuthorId}"
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
