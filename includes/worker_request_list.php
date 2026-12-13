<!-- Pending Booking Requests -->
<div class="card mb-3" id="incoming-requests">
  <div class="flex-between mb-2">
    <h3>Incoming Requests <span class="badge badge-warning"><?= count($pendingBookings) ?></span></h3>
  </div>
  <?php if (empty($pendingBookings)): ?>
  <div class="empty-state" style="padding:2rem">
    <div class="icon"><?= svgIcon('clipboard', 48, 'icon-xl') ?></div>
    <h3>No pending requests</h3>
    <p>New requests appear here whether they arrive while you are online or as advance requests while offline.</p>
  </div>
  <?php else: ?>
  <div class="offer-comparison-grid" style="display:grid;gap:1rem">
    <?php foreach ($pendingBookings as $b): ?>
    <div class="booking-card booking-offer-card" id="booking-<?= (int)$b['id'] ?>" data-request-id="<?= (int)$b['id'] ?>" data-dispatch-deadline="<?= e(date(DATE_ATOM, AppointmentValidator::pendingRequestDeadline($b))) ?>">
      <div class="booking-header">
        <div class="booking-offer-details">
          <div class="booking-offer-top">
            <h4 class="booking-offer-title"><?= getCategoryIconSvg($b['cat_icon'] ?? $b['cat_name'], 18) ?> <span><?= e($b['cat_name']) ?></span></h4>
            <div class="booking-offer-pills">
              <span data-status="pending" aria-live="polite" aria-atomic="true"><?= !empty($b['is_advance_booking']) ? 'Advance request · respond' : 'New request · respond' ?></span>
              <?php if (!empty($b['is_advance_booking'])): ?>
                <span class="badge badge-info"><?= svgIcon('calendar', 12, 'icon-xs') ?> Advance booking</span>
              <?php endif; ?>
              <?php if (strtotime($b['scheduled_at']) <= time() + 86400): ?>
                <span class="badge badge-warning"><?= svgIcon('alert', 12, 'icon-xs') ?> Needs prompt response</span>
              <?php endif; ?>
            </div>
          </div>

          <div class="offer-metadata">
            <div class="booking-meta-row">
              <div class="booking-meta-item">
                <span class="meta-label">Customer</span>
                <strong class="meta-val customer-name"><?= e($b['customer_name']) ?></strong>
              </div>
              <div class="booking-meta-item">
                <span class="meta-label">Requested Schedule</span>
                <strong class="meta-val schedule-time"><?= svgIcon('calendar', 14, 'icon-sm') ?> <?= date('M d, Y · g:i A', strtotime($b['scheduled_at'])) ?></strong>
              </div>
            </div>

            <div class="booking-meta-row">
              <div class="booking-meta-item">
                <span class="meta-label">Estimated Work &amp; Labor</span>
                <span class="meta-val">
                  <strong class="price-val"><?= $b['estimated_labor_cost'] === null ? 'Not available' : '₱' . number_format((float)$b['estimated_labor_cost'], 2) ?></strong>
                  <span class="text-muted">· <?= $b['estimated_duration_hours'] === null ? 'Duration N/A' : e((string)$b['estimated_duration_hours']) . ' hours' ?></span>
                </span>
              </div>
              <div class="booking-meta-item">
                <span class="meta-label">Location &amp; Distance</span>
                <span class="meta-val location-val">
                  <span class="address-text" title="<?= e($b['address']) ?>"><?= svgIcon('pin', 14, 'icon-sm') ?> <?= e($b['address']) ?></span>
                  <?php $distance = workerOfferDistance($b); ?>
                  <span class="text-muted distance-text"><?= $distance === null ? 'Approximate distance unavailable' : e((string)$distance) . ' km straight-line' ?></span>
                </span>
              </div>
            </div>

            <div class="offer-description">
              <span class="meta-label">Job description</span>
              <div class="notes-box"><?= !empty($b['notes']) ? nl2br(e($b['notes'])) : '<em class="text-muted">No specific description provided by customer.</em>' ?></div>
            </div>

            <div class="booking-meta-submission text-muted">
              Submitted <?= e(date('M d, Y · g:i A', strtotime($b['created_at']))) ?> · Asia/Manila
            </div>
          </div>
        </div>
      </div>

      <?php $ackVersion = empty($b['policy_ack_required']) ? '' : $b['cancellation_policy_version']; ?>

      <div class="offer-deadline">
        <?= svgIcon('time', 14, 'icon-sm') ?>
        <span>Respond by <strong><?= e(date('M d, g:i A', AppointmentValidator::pendingRequestDeadline($b))) ?></strong> <span class="text-muted">(Asia/Manila)</span></span>
      </div>

      <div class="booking-actions">
        <button type="button" onclick="acceptBooking(<?= $b['id'] ?>, '<?= csrf() ?>', this.dataset.policyVersion)" data-policy-version="<?= e($ackVersion) ?>" class="btn btn-secondary btn-booking-accept"><?= svgIcon('checkmark', 16, 'icon-sm') ?> Accept</button>
        <div class="booking-actions-secondary">
          <button type="button" class="btn btn-ghost btn-sm" onclick="FixItProWorkerDashboard.openRequest(<?= (int)$b['id'] ?>)" aria-label="View request">View Details</button>
          <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= $b['id'] ?>" class="btn btn-ghost btn-sm"><?= svgIcon('message', 16, 'icon-sm') ?> Message</a>
        </div>
        <button type="button" onclick="declineBooking(<?= $b['id'] ?>, '<?= csrf() ?>', '<?= addslashes(e($b['customer_name'])) ?>')" class="btn btn-outline-danger btn-booking-decline btn-sm"><?= svgIcon('x-mark', 16, 'icon-sm') ?> Decline</button>
      </div>
      <?php
        $scheduleBooking = $b;
        $bookingSchedule = $scheduleDataById[(int)$b['id']] ?? ['total_days'=>(int)($b['total_days'] ?? 0), 'total_minutes'=>(int)($b['total_minutes'] ?? 0), 'sessions'=>[]];
        include __DIR__ . '/partials/multiday_schedule.php';
      ?>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

