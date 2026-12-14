<?php
/**
 * FixItPro — Shared Cash Payment Acknowledgment View Helpers
 */

require_once __DIR__ . '/classes/PaymentAcknowledgmentService.php';

function paymentStatusBadge(?string $status): string
{
    $key = $status ?: 'unrecorded';
    $allowed = ['not_received', 'pending_customer', 'confirmed', 'disputed', 'unrecorded'];
    if (!in_array($key, $allowed, true)) {
        $key = 'unrecorded';
    }
    $label = PaymentAcknowledgmentService::statusLabel($status);
    return '<span class="payment-ack-badge payment-ack-badge--' . e($key) . '">' . e($label) . '</span>';
}

function renderPaymentEventTimeline(PDO $pdo, int $bookingId, string $summaryLabel = 'Payment acknowledgment history'): void
{
    $events = PaymentAcknowledgmentService::getEventsForBooking($pdo, $bookingId);
    if (!$events) {
        return;
    }
    ?>
    <details class="payment-audit-details">
      <summary><?= e($summaryLabel) ?> (<?= count($events) ?>)</summary>
      <ol class="booking-cancellation-timeline" style="margin-top:.5rem;">
        <?php foreach ($events as $event):
          $eventLabel = match ($event['event_type']) {
              'recorded_cash' => 'Cash amount reported',
              'updated_cash' => 'Reported amount updated',
              'marked_not_received' => 'Marked not yet received',
              'customer_confirmed' => 'Customer confirmed payment',
              'customer_disputed' => 'Customer reported discrepancy',
              default => ucwords(str_replace('_', ' ', (string)$event['event_type'])),
          };
        ?>
        <li class="booking-cancellation-timeline-item">
          <div class="booking-cancellation-timeline-head">
            <strong><?= e($eventLabel) ?> (v<?= (int)$event['record_version'] ?>)</strong>
            <span class="booking-cancellation-timeline-meta">
              <?= e(ucfirst((string)$event['actor_role'])) ?> · <?= e(date('M j, Y g:i A', strtotime((string)$event['created_at']))) ?>
            </span>
          </div>
          <?php if ($event['new_amount'] !== null): ?>
            <p class="booking-cancellation-timeline-amount payment-money">Amount: ₱<?= number_format((float)$event['new_amount'], 2) ?></p>
          <?php elseif ($event['previous_amount'] !== null): ?>
            <p class="booking-cancellation-timeline-amount payment-money">Previous reported amount: ₱<?= number_format((float)$event['previous_amount'], 2) ?></p>
          <?php endif; ?>
          <?php if (!empty($event['note'])): ?>
            <p class="booking-cancellation-timeline-note"><?= e((string)$event['note']) ?></p>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ol>
    </details>
    <?php
}

function renderWorkerPaymentModal(
    PDO $pdo,
    array $booking,
    ?array $payment,
    string $redirectTo,
    string $buttonLabel = 'Record Cash Payment',
    string $buttonClass = 'btn btn-sm btn-primary'
): void {
    if (!PaymentAcknowledgmentService::installed($pdo)) {
        return;
    }
    if (($booking['status'] ?? '') !== 'completed') {
        return;
    }

    static $dialogSeq = 0;
    $dialogSeq++;
    $bookingId = (int)($booking['booking_id'] ?? $booking['id'] ?? 0);
    $dialogId = 'workerPaymentModal-' . $bookingId . '-' . $dialogSeq;
    $titleId = $dialogId . '-title';
    $status = $payment['status'] ?? null;
    $isLocked = in_array($status, [
        PaymentAcknowledgmentService::STATUS_CONFIRMED,
        PaymentAcknowledgmentService::STATUS_DISPUTED,
    ], true);
    $estimate = $booking['estimated_labor_cost'] ?? null;
    $customerName = $booking['customer_name'] ?? 'Customer';
    $serviceName = $booking['service_name'] ?? ($booking['cat_name'] ?? 'Service');
    $reportedValue = ($payment && $payment['reported_amount'] !== null)
        ? number_format((float)$payment['reported_amount'], 2, '.', '')
        : '';
    ?>
    <button type="button" class="<?= e($buttonClass) ?>" data-cancellation-modal-open="<?= e($dialogId) ?>">
      <?= e($buttonLabel) ?>
    </button>
    <dialog id="<?= e($dialogId) ?>" class="workflow-dialog booking-cancellation-dialog" aria-labelledby="<?= e($titleId) ?>">
      <div class="booking-cancellation-dialog-shell">
        <header class="booking-cancellation-dialog-header">
          <div class="booking-cancellation-dialog-heading">
            <h4 id="<?= e($titleId) ?>" class="booking-cancellation-dialog-title">
              <?= $isLocked ? 'Cash Payment Record' : ($status === 'pending_customer' ? 'Update Cash Payment' : 'Record Cash Payment') ?>
            </h4>
            <p class="booking-cancellation-dialog-subtitle">
              Booking #<?= $bookingId ?> · <?= e($serviceName) ?> · <?= e($customerName) ?>
            </p>
          </div>
          <button type="button" class="btn btn-ghost booking-cancellation-dialog-close" data-cancellation-dialog-close aria-label="Close cash payment dialog">&times;</button>
        </header>

        <div class="booking-cancellation-dialog-body" style="display:flex;flex-direction:column;gap:.875rem;padding:1.125rem 1.25rem;">
          <div class="payment-dialog-estimate">
            <div>Original booking estimate: <strong><?= $estimate !== null ? 'Est. ₱' . number_format((float)$estimate, 2) : 'Unavailable' ?></strong></div>
            <div style="margin-top:.25rem;font-size:.8rem;color:var(--text-muted);">
              Record the actual cash received from the customer. Only customer-confirmed amounts count toward mutually acknowledged earnings.
            </div>
          </div>

          <div style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;flex-wrap:wrap;">
            <span>Current status: <?= paymentStatusBadge($status) ?></span>
            <?php if ($payment): ?>
              <span style="font-size:.78rem;color:var(--text-muted);">Version <?= (int)$payment['version'] ?> · Updated <?= e(date('M j, Y g:i A', strtotime((string)$payment['worker_submitted_at']))) ?></span>
            <?php endif; ?>
          </div>

          <div class="alert alert-danger alert-persistent" data-payment-error role="alert" hidden style="margin:0;"></div>

          <?php if ($isLocked): ?>
            <div class="payment-dialog-estimate">
              <?php if ($status === PaymentAcknowledgmentService::STATUS_CONFIRMED): ?>
                <div><strong>Mutually Acknowledged Cash:</strong> <span class="payment-money">₱<?= number_format((float)$payment['confirmed_amount'], 2) ?></span></div>
                <div style="margin-top:.25rem;">Confirmed by customer on <?= e(date('M j, Y g:i A', strtotime((string)$payment['customer_responded_at']))) ?>. Locked against edits.</div>
              <?php else: ?>
                <div><strong>Disputed Reported Cash:</strong> <span class="payment-money">₱<?= number_format((float)$payment['reported_amount'], 2) ?></span></div>
                <div style="margin-top:.25rem;">
                  Linked dispute #<?= (int)$payment['complaint_id'] ?> (<?= e(ucwords(str_replace('_', ' ', (string)($payment['complaint_status'] ?? 'open')))) ?>). Locked during administrative review.
                </div>
              <?php endif; ?>
            </div>
          <?php else: ?>
            <form method="POST" action="<?= BASE_URL ?>/api/payment_acknowledgment.php" data-payment-form class="no-loader" style="display:flex;flex-direction:column;gap:.875rem;margin:0;padding:0;">
              <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
              <input type="hidden" name="action" value="record_cash">
              <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
              <input type="hidden" name="redirect_to" value="<?= e($redirectTo) ?>">

              <label class="booking-cancellation-field">
                Actual cash received (₱)
                <input
                  type="number"
                  name="reported_amount"
                  class="form-control payment-money"
                  min="0.01"
                  max="99999999.99"
                  step="0.01"
                  required
                  value="<?= e($reportedValue) ?>"
                  placeholder="0.00"
                >
              </label>

              <label class="booking-cancellation-field">
                Note for customer (optional)
                <textarea
                  name="worker_note"
                  class="form-control"
                  rows="2"
                  maxlength="500"
                  placeholder="Optional details about cash handed over (e.g., exact cash paid on completion)"
                ><?= e((string)($payment['worker_note'] ?? '')) ?></textarea>
              </label>

              <footer class="booking-cancellation-form-actions booking-cancellation-dialog-footer" style="margin-top:0;">
                <button type="button" class="btn btn-outline btn-sm booking-cancellation-dismiss" data-cancellation-dialog-close>Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm booking-cancellation-submit">
                  <?= $status === 'pending_customer' ? 'Update Reported Cash' : 'Submit Cash Payment' ?>
                </button>
              </footer>
            </form>
          <?php endif; ?>
        </div>

        <?php if (!$isLocked && $status !== PaymentAcknowledgmentService::STATUS_NOT_RECEIVED): ?>
          <form method="POST" action="<?= BASE_URL ?>/api/payment_acknowledgment.php" data-payment-form class="no-loader payment-secondary-box">
            <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
            <input type="hidden" name="action" value="mark_not_received">
            <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
            <input type="hidden" name="redirect_to" value="<?= e($redirectTo) ?>">
            <p><?= $status === 'pending_customer' ? 'Reported in error before collecting cash? Mark this booking as not yet received.' : 'Did the customer arrange to pay later or has cash not yet been handed over?' ?></p>
            <button type="submit" class="btn btn-outline btn-sm">Payment Not Yet Received</button>
          </form>
        <?php endif; ?>

        <?php renderPaymentEventTimeline($pdo, $bookingId, 'Payment record trail'); ?>
      </div>
    </dialog>
    <?php
}

function renderCustomerPaymentSection(PDO $pdo, array $booking, ?array $payment, string $redirectTo): void
{
    if (!PaymentAcknowledgmentService::installed($pdo)) {
        return;
    }
    if (($booking['status'] ?? '') !== 'completed') {
        return;
    }

    static $custDialogSeq = 0;
    $custDialogSeq++;
    $bookingId = (int)$booking['id'];
    $status = $payment['status'] ?? null;
    $serviceName = (string)($booking['cat_name'] ?? ($booking['service_name'] ?? 'Service'));
    $workerName = (string)($booking['worker_name'] ?? 'Worker');
    $estimate = $booking['estimated_labor_cost'] ?? null;
    ?>
    <div class="payment-customer-card" id="payment-ack-booking-<?= $bookingId ?>">
      <div class="payment-customer-card-head">
        <?= paymentStatusBadge($status) ?>
        <?php if ($payment && $payment['reported_amount'] !== null): ?>
          <span class="payment-customer-amount">
            <?= $status === 'confirmed' ? 'Confirmed cash: ' : 'Worker reported: ' ?>₱<?= number_format((float)($status === 'confirmed' ? $payment['confirmed_amount'] : $payment['reported_amount']), 2) ?>
          </span>
        <?php endif; ?>
      </div>

      <?php if (!$payment): ?>
        <div class="payment-customer-meta">
          Cash arranged directly with the worker. No cash payment acknowledgment has been recorded by the worker yet.
        </div>
      <?php elseif ($status === PaymentAcknowledgmentService::STATUS_NOT_RECEIVED): ?>
        <div class="payment-customer-meta">
          Worker marked cash payment as <strong>not yet received</strong> on <?= e(date('M j, Y g:i A', strtotime((string)$payment['worker_submitted_at']))) ?>.
          <?php if (!empty($payment['worker_note'])): ?>
            <div style="margin-top:.2rem;">Note: <?= e((string)$payment['worker_note']) ?></div>
          <?php endif; ?>
        </div>
      <?php elseif ($status === PaymentAcknowledgmentService::STATUS_PENDING_CUSTOMER): ?>
        <?php
          $reportedAmtFormatted = number_format((float)$payment['reported_amount'], 2);
          $reportedAmtFixed = number_format((float)$payment['reported_amount'], 2, '.', '');
          $version = (int)$payment['version'];
          $confirmDialogId = "custConfirmPay-{$bookingId}-{$custDialogSeq}";
          $disputeDialogId = "custDisputePay-{$bookingId}-{$custDialogSeq}";
        ?>
        <div class="payment-customer-meta">
          Reported by <?= e($workerName) ?> on <?= e(date('M j, Y g:i A', strtotime((string)$payment['worker_submitted_at']))) ?> (Record v<?= $version ?>).
          <?php if (!empty($payment['worker_note'])): ?>
            <div style="margin-top:.2rem;">Worker note: <?= e((string)$payment['worker_note']) ?></div>
          <?php endif; ?>
          <div style="margin-top:.2rem;">This stays pending until you confirm or report a discrepancy.</div>
        </div>
        <div class="payment-customer-actions">
          <button type="button" class="btn btn-sm btn-success" data-cancellation-modal-open="<?= e($confirmDialogId) ?>">
            <?= svgIcon('checkmark', 14) ?> Confirm Payment
          </button>
          <button type="button" class="btn btn-sm btn-outline" data-cancellation-modal-open="<?= e($disputeDialogId) ?>">
            <?= svgIcon('alert', 14) ?> Report Discrepancy
          </button>
        </div>

        <dialog id="<?= e($confirmDialogId) ?>" class="workflow-dialog booking-cancellation-dialog" aria-labelledby="<?= e($confirmDialogId) ?>-title">
          <div class="booking-cancellation-dialog-shell">
            <header class="booking-cancellation-dialog-header">
              <div class="booking-cancellation-dialog-heading">
                <h4 id="<?= e($confirmDialogId) ?>-title" class="booking-cancellation-dialog-title">Confirm Cash Payment</h4>
                <p class="booking-cancellation-dialog-subtitle">Booking #<?= $bookingId ?> · <?= e($serviceName) ?> · <?= e($workerName) ?></p>
              </div>
              <button type="button" class="btn btn-ghost booking-cancellation-dialog-close" data-cancellation-dialog-close aria-label="Close confirm payment dialog">&times;</button>
            </header>
            <form method="POST" action="<?= BASE_URL ?>/api/payment_acknowledgment.php" data-payment-form class="booking-cancellation-form booking-cancellation-dialog-body no-loader">
              <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
              <input type="hidden" name="action" value="confirm_payment">
              <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
              <input type="hidden" name="expected_version" value="<?= $version ?>">
              <input type="hidden" name="expected_amount" value="<?= e($reportedAmtFixed) ?>">
              <input type="hidden" name="redirect_to" value="<?= e($redirectTo) ?>">
              <div class="payment-dialog-estimate">
                <div>Worker reported cash received: <strong>₱<?= e($reportedAmtFormatted) ?></strong></div>
                <div style="margin-top:.2rem;">Booking estimate: <strong><?= $estimate !== null ? 'Est. ₱' . number_format((float)$estimate, 2) : 'Unavailable' ?></strong></div>
              </div>
              <p class="booking-cancellation-dialog-note">
                Confirm only if ₱<?= e($reportedAmtFormatted) ?> matches the cash amount paid for this job. Once confirmed, this amount cannot be changed silently.
              </p>
              <div class="alert alert-danger alert-persistent" data-payment-error role="alert" hidden style="margin:0;"></div>
              <footer class="booking-cancellation-form-actions booking-cancellation-dialog-footer">
                <button type="button" class="btn btn-outline btn-sm booking-cancellation-dismiss" data-cancellation-dialog-close>Cancel</button>
                <button type="submit" class="btn btn-success btn-sm booking-cancellation-submit">Confirm ₱<?= e($reportedAmtFormatted) ?> Paid</button>
              </footer>
            </form>
          </div>
        </dialog>

        <dialog id="<?= e($disputeDialogId) ?>" class="workflow-dialog booking-cancellation-dialog" aria-labelledby="<?= e($disputeDialogId) ?>-title">
          <div class="booking-cancellation-dialog-shell">
            <header class="booking-cancellation-dialog-header">
              <div class="booking-cancellation-dialog-heading">
                <h4 id="<?= e($disputeDialogId) ?>-title" class="booking-cancellation-dialog-title">Report Cash Discrepancy</h4>
                <p class="booking-cancellation-dialog-subtitle">Booking #<?= $bookingId ?> · <?= e($serviceName) ?> · <?= e($workerName) ?></p>
              </div>
              <button type="button" class="btn btn-ghost booking-cancellation-dialog-close" data-cancellation-dialog-close aria-label="Close discrepancy dialog">&times;</button>
            </header>
            <form method="POST" action="<?= BASE_URL ?>/api/payment_acknowledgment.php" enctype="multipart/form-data" data-payment-form class="booking-cancellation-form booking-cancellation-dialog-body no-loader">
              <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
              <input type="hidden" name="action" value="report_discrepancy">
              <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
              <input type="hidden" name="expected_version" value="<?= $version ?>">
              <input type="hidden" name="redirect_to" value="<?= e($redirectTo) ?>">
              <div class="payment-dialog-estimate">
                <div>Worker reported amount: <strong>₱<?= e($reportedAmtFormatted) ?></strong> (v<?= $version ?>)</div>
                <div style="margin-top:.2rem;">Files a cash discrepancy report for administrator review. Filing does not trigger automatic account suspension.</div>
              </div>
              <label class="booking-cancellation-field">
                Summary *
                <input type="text" name="subject" class="form-control" required minlength="3" maxlength="255" value="Cash payment amount discrepancy">
              </label>
              <label class="booking-cancellation-field">
                Explain the discrepancy (actual amount paid or what happened) *
                <textarea name="description" class="form-control" rows="3" required minlength="10" maxlength="2000" placeholder="Example: I paid ₱500 in cash directly to the worker, not ₱750."></textarea>
              </label>
              <label class="booking-cancellation-field">
                Optional photo / receipt (JPG, PNG, WebP, or PDF)
                <input type="file" name="evidence" class="form-control" accept="image/jpeg,image/png,image/webp,application/pdf">
              </label>
              <div class="alert alert-danger alert-persistent" data-payment-error role="alert" hidden style="margin:0;"></div>
              <footer class="booking-cancellation-form-actions booking-cancellation-dialog-footer">
                <button type="button" class="btn btn-outline btn-sm booking-cancellation-dismiss" data-cancellation-dialog-close>Cancel</button>
                <button type="submit" class="btn btn-danger btn-sm booking-cancellation-submit">Submit Discrepancy Report</button>
              </footer>
            </form>
          </div>
        </dialog>
      <?php elseif ($status === PaymentAcknowledgmentService::STATUS_CONFIRMED): ?>
        <div class="payment-customer-meta">
          Confirmed by you on <?= e(date('M j, Y g:i A', strtotime((string)$payment['customer_responded_at']))) ?>. Amount is locked.
        </div>
      <?php elseif ($status === PaymentAcknowledgmentService::STATUS_DISPUTED): ?>
        <div class="payment-customer-meta">
          Discrepancy report #<?= (int)$payment['complaint_id'] ?> filed (<?= e(ucwords(str_replace('_', ' ', (string)($payment['complaint_status'] ?? 'open')))) ?>). Under administrator review.
        </div>
      <?php endif; ?>
    </div>
    <?php
}

