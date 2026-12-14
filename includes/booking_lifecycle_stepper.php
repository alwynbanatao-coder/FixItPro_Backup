<?php
/**
 * FixItPro — Shared 5-Step Specific-Service Lifecycle Stepper & Turn-Ownership Banner
 * Ensures symmetric stage visibility for both Customer (tracking.php) and Worker (dashboard.php).
 */
if (!function_exists('renderBookingLifecycleStepper')) {
    function renderBookingLifecycleStepper(array $booking, string $viewerRole, array $state = []): string {
        $status = strtolower((string)($booking['status'] ?? 'pending'));
        $isCustomer = ($viewerRole === ROLE_CUSTOMER);
        $counterparty = $isCustomer ? 'worker' : 'customer';
        $counterpartyCap = $isCustomer ? 'Worker' : 'Customer';

        $steps = [
            1 => '1. Quotation',
            2 => '2. Travel & Arrival',
            3 => '3. Safety Check',
            4 => '4. Work & Completion',
            5 => '5. Cash & Review',
        ];

        $safetyDone = !empty($state['safety_confirmed']) || $status === 'in_progress' || $status === 'completed';
        $viewerSafetyDone = !empty($state['viewer_safety_confirmed']);
        $completionReported = !empty($state['completion_reported']);
        $completionDisputed = !empty($state['completion_disputed']);
        $viewerCashDone = !empty($state['viewer_cash_confirmed']);
        $bothCashDone = !empty($state['both_cash_confirmed']);
        $cashDisputed = !empty($state['cash_disputed']);
        $readinessRequested = !empty($state['readiness_requested']);
        $quoteOffered = !empty($state['quote_offered']);
        $reviewUrl = (string)($state['review_url'] ?? '');

        $activeStep = 1;
        $turnState = 'waiting';
        $turnLabel = 'In progress';
        $turnDetail = '';

        if (in_array($status, ['cancelled', 'declined', 'expired', 'no_show', 'ended_early', 'unavailable_conflict'], true)) {
            $activeStep = 0;
            $turnState = 'closed';
            if ($status === 'ended_early') {
                $turnLabel = 'Ended Early';
                $turnDetail = 'Work ended early — settlement and review follow the recorded booking resolution.';
            } elseif ($status === 'unavailable_conflict') {
                $turnLabel = 'Schedule Conflict';
                $turnDetail = 'This appointment slot is no longer available. Choose another time or worker.';
            } else {
                $turnLabel = 'Booking ' . ucwords(str_replace('_', ' ', $status));
                $turnDetail = 'This booking is closed. No further lifecycle actions are required.';
            }
        } elseif ($status === 'quotation_pending' || $status === 'pending') {
            $activeStep = 1;
            if ($quoteOffered) {
                $turnState = $isCustomer ? 'your_turn' : 'waiting';
                $turnLabel = $isCustomer ? 'Your Action Needed' : 'Waiting for Customer';
                $turnDetail = $isCustomer
                    ? 'Review the worker\'s itemized quotation and accept to reserve your appointment.'
                    : 'Your quotation has been published. Waiting for the customer to review and accept.';
            } else {
                $turnState = $isCustomer ? 'waiting' : 'your_turn';
                $turnLabel = $isCustomer ? 'Waiting for Worker' : 'Your Action Needed';
                $turnDetail = $isCustomer
                    ? 'The worker is reviewing your service request to prepare an itemized quotation.'
                    : 'Review the customer\'s scope and publish an itemized fixed or unit-based quotation.';
            }
        } elseif ($status === 'reschedule_requested') {
            $activeStep = 2;
            $reschedBy = strtolower((string)($booking['reschedule_requested_by'] ?? 'worker'));
            $viewerRoleKey = $isCustomer ? 'customer' : 'worker';
            if ($reschedBy !== $viewerRoleKey) {
                $turnState = 'your_turn';
                $turnLabel = 'Your Action Needed';
                $turnDetail = 'Review and accept or reject the proposed schedule change.';
            } else {
                $turnState = 'waiting';
                $turnLabel = 'Waiting for ' . $counterpartyCap;
                $turnDetail = 'Your proposed schedule change is awaiting confirmation.';
            }
        } elseif ($status === 'overdue') {
            $activeStep = 2;
            $turnState = 'your_turn';
            $turnLabel = 'Follow-up Needed';
            $turnDetail = 'This appointment passed its scheduled window. Review travel/delay remedies or update the booking status.';
        } elseif ($status === 'accepted') {
            $activeStep = 2;
            if ($readinessRequested) {
                $turnState = $isCustomer ? 'your_turn' : 'waiting';
                $turnLabel = $isCustomer ? 'Your Action Needed' : 'Waiting for Customer';
                $turnDetail = $isCustomer
                    ? 'The worker requested appointment-day readiness confirmation so travel can begin.'
                    : 'Readiness confirmation sent. Waiting for the customer to confirm before departure.';
            } else {
                $turnState = $isCustomer ? 'waiting' : 'your_turn';
                $turnLabel = $isCustomer ? 'Waiting for Worker' : 'Your Action Needed';
                $turnDetail = $isCustomer
                    ? 'Appointment confirmed. Waiting for the worker to request readiness on your scheduled day.'
                    : 'Request customer readiness and start authorized travel on the scheduled appointment day.';
            }
        } elseif ($status === 'arrived') {
            $activeStep = 3;
            if (!$safetyDone && !$viewerSafetyDone) {
                $turnState = 'your_turn';
                $turnLabel = 'Your Action Needed';
                $turnDetail = 'Confirm the work-area safety check so work can officially begin.';
            } elseif (!$safetyDone) {
                $turnState = 'waiting';
                $turnLabel = 'Waiting for ' . $counterpartyCap;
                $turnDetail = 'You confirmed the safety check. Waiting for the ' . $counterparty . ' to confirm.';
            } else {
                $activeStep = 4;
                $turnState = $isCustomer ? 'waiting' : 'your_turn';
                $turnLabel = $isCustomer ? 'Waiting for Worker' : 'Your Action Needed';
                $turnDetail = $isCustomer
                    ? 'Safety check complete. Waiting for the worker to start work.'
                    : 'Safety check complete. Start the service now.';
            }
        } elseif ($status === 'in_progress') {
            $activeStep = 4;
            if ($completionDisputed) {
                $turnState = 'waiting';
                $turnLabel = 'Under Admin Review';
                $turnDetail = 'Work completion is disputed and awaiting settlement/administrator review.';
            } elseif ($completionReported) {
                $turnState = $isCustomer ? 'your_turn' : 'waiting';
                $turnLabel = $isCustomer ? 'Your Action Needed' : 'Waiting for Customer';
                $turnDetail = $isCustomer
                    ? 'The worker submitted a completion report. Verify the completed work to proceed to cash settlement.'
                    : 'Completion report submitted. Waiting for the customer to confirm completion.';
            } else {
                $turnState = $isCustomer ? 'waiting' : 'your_turn';
                $turnLabel = $isCustomer ? 'Work In Progress' : 'Your Action Needed';
                $turnDetail = $isCustomer
                    ? 'Work is underway on your agreed quotation services.'
                    : 'Complete the agreed services and submit your completion report when finished.';
            }
        } elseif ($status === 'completed') {
            $activeStep = 5;
            if ($cashDisputed) {
                $turnState = 'waiting';
                $turnLabel = 'Cash Discrepancy Under Review';
                $turnDetail = 'Cash payment discrepancy was reported and is under administrator review.';
            } elseif ($bothCashDone) {
                $turnState = 'complete';
                $turnLabel = 'Completed — Cash Confirmed';
                $turnDetail = 'Both parties acknowledged cash payment. Submit your 7-day dual-blind review.';
            } elseif (!$viewerCashDone) {
                $turnState = 'your_turn';
                $turnLabel = 'Your Action Needed';
                $turnDetail = 'Acknowledge cash payment to finalize this booking and unlock the 7-day review.';
            } else {
                $turnState = 'waiting';
                $turnLabel = 'Waiting for ' . $counterpartyCap;
                $turnDetail = 'Your cash confirmation is recorded. Waiting for the ' . $counterparty . ' to confirm.';
            }
        }

        $html = '<div class="fx-lifecycle-shell" role="region" aria-label="Booking lifecycle progress" aria-live="polite" aria-atomic="true">';
        $html .= '<div class="fx-turn-banner is-' . e($turnState) . '">';
        $html .= '<div class="fx-turn-copy">';
        $html .= '<span class="fx-turn-pill is-' . e($turnState) . '">' . e($turnLabel) . '</span>';
        $html .= '<span class="fx-turn-detail">' . e($turnDetail) . '</span>';
        $html .= '</div>';
        if ($turnState === 'complete' && $reviewUrl !== '') {
            $html .= '<a class="btn btn-primary btn-sm" href="' . e($reviewUrl) . '">Submit 7-Day Review →</a>';
        }
        $html .= '</div>';

        $html .= '<div class="lifecycle-stepper fx-shared-stepper" aria-label="Service lifecycle steps">';
        foreach ($steps as $num => $label) {
            $isDone = ($activeStep > 0 && ($num < $activeStep || ($activeStep === 5 && $bothCashDone)));
            $isCurrent = ($activeStep > 0 && $num === $activeStep && !$isDone);
            $cls = $isDone ? 'is-done' : ($isCurrent ? 'is-current' : '');
            $badge = $isDone ? '✓' : (string)$num;
            $html .= '<div class="lifecycle-step ' . $cls . '"><span class="lifecycle-step-num tabular-nums">' . $badge . '</span><span>' . e($label) . '</span></div>';
        }
        $html .= '</div></div>';
        return $html;
    }
}
