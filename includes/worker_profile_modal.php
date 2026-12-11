<?php $modalSpecificQuote = isset($pdo) && BookingPricing::specificQuoteEnabled($pdo); ?>
  <!-- Worker Profile Pop-up Modal -->
  <div id="workerProfileModal" class="worker-modal-overlay" data-specific-quote="<?= $modalSpecificQuote ? '1' : '0' ?>" hidden role="dialog" aria-modal="true" aria-labelledby="workerModalName" onclick="closeWorkerProfileModal()">
    <div class="worker-modal-card" onclick="event.stopPropagation()">
      <div class="worker-modal-header">
        <div class="worker-modal-identity">
          <div class="worker-modal-avatar" id="workerModalAvatar"></div>
          <div class="worker-modal-identity-info">
            <div class="worker-modal-title-row">
              <h3 id="workerModalName" class="worker-modal-name">Worker Name</h3>
              <span id="workerModalVerified" class="badge badge-success worker-modal-badge-verified">
                <?= svgIcon('checkmark', 12) ?> Verified Pro
              </span>
            </div>
            <div class="worker-modal-sub-row">
              <span id="workerModalStatusPill" class="popup-status-pill badge-available">
                <span class="popup-pill-dot"></span> <span id="workerModalStatusText">Available</span>
              </span>
              <span id="workerModalRatingText" class="worker-rating-text" style="font-size:0.85rem;">
                <?= svgIcon('star', 13) ?> <span id="workerModalRatingSpan">4.5 (12 reviews)</span>
              </span>
              <span class="worker-modal-area-pill">
                <?= svgIcon('pin', 12) ?> Bacolod City
              </span>
            </div>
          </div>
        </div>
        <button type="button" class="worker-modal-close-btn" onclick="closeWorkerProfileModal()" aria-label="Close profile">
          <?= svgIcon('x-mark', 18) ?>
        </button>
      </div>

      <div class="worker-modal-body">
        <p id="workerModalLoadStatus" class="worker-modal-load-status" role="status" aria-live="polite" hidden></p>
        <!-- Quick Stats Grid -->
        <div class="worker-modal-stats-grid">
          <div class="worker-modal-stat-box">
            <span class="stat-value" id="workerModalJobs">0</span>
            <span class="stat-label">Jobs Done</span>
          </div>
          <div class="worker-modal-stat-box">
            <span class="stat-value" id="workerModalExp">0 yrs</span>
            <span class="stat-label">Experience</span>
          </div>
          <?php if (!$modalSpecificQuote): ?>
          <div class="worker-modal-stat-box">
            <span class="stat-value" id="workerModalRate">₱0/hr</span>
            <span class="stat-label">Listed Rate</span>
          </div>
          <div class="worker-modal-stat-box">
            <span class="stat-value" id="workerModalMinLabor">₱0</span>
            <span class="stat-label">Min. Labor</span>
          </div>
          <?php endif; ?>
        </div>

        <!-- About / Professional Introduction -->
        <div class="worker-modal-section">
          <h4 class="worker-modal-section-title"><?= svgIcon('user', 14) ?> Professional Introduction</h4>
          <p id="workerModalBio" class="worker-modal-bio-text">No introduction provided.</p>
        </div>

        <!-- Offered Services & Rates -->
        <div class="worker-modal-section">
          <h4 class="worker-modal-section-title"><?= svgIcon('wrench', 14) ?> <?= $modalSpecificQuote ? 'Services Offered' : 'Services &amp; Listed Rates' ?></h4>
          <div id="workerModalServicesList" class="worker-modal-services-chips"></div>
        </div>

        <div class="worker-modal-section" id="workerModalAvailabilitySection">
          <h4 class="worker-modal-section-title"><?= svgIcon('calendar', 14) ?> Availability</h4>
          <p id="workerModalAvailabilityNote" class="worker-modal-bio-text">Loading availability details…</p>
        </div>

        <div class="worker-modal-section" id="workerModalPortfolioSection">
          <h4 class="worker-modal-section-title"><?= svgIcon('image', 14) ?> Portfolio</h4>
          <div id="workerModalPortfolioList" class="worker-modal-portfolio-list"></div>
        </div>

        <!-- Verified Trade Credentials -->
        <div class="worker-modal-section" id="workerModalCertsSection">
          <h4 class="worker-modal-section-title"><?= svgIcon('shield', 14) ?> Verified Credentials</h4>
          <div id="workerModalCertsList" class="worker-modal-certs-list"></div>
        </div>

        <!-- Customer Feedback & Reviews -->
        <div class="worker-modal-section">
          <h4 class="worker-modal-section-title"><?= svgIcon('star', 14) ?> Customer Feedback &amp; Reviews</h4>
          <div id="workerModalRatingBreakdown" class="worker-modal-rating-breakdown">
            <div class="rating-subscore"><span>Punctuality</span><strong id="workerModalPunctuality">—</strong></div>
            <div class="rating-subscore"><span>Quality</span><strong id="workerModalQuality">—</strong></div>
            <div class="rating-subscore"><span>Communication</span><strong id="workerModalCommunication">—</strong></div>
          </div>
          <div id="workerModalReviewsList" class="worker-modal-reviews-list"></div>
        </div>
      </div>

      <div class="worker-modal-footer">
        <a id="workerModalFullProfileLink" href="#" target="_blank" class="btn btn-ghost btn-sm">
          Open Full Page ↗
        </a>
        <div class="worker-modal-footer-actions">
          <button type="button" class="btn btn-ghost btn-sm" onclick="closeWorkerProfileModal()">Close</button>
          <button type="button" class="btn btn-primary btn-sm" id="btnWorkerModalSelect" style="display:inline-flex;align-items:center;gap:6px;">
            <?= svgIcon('checkmark', 14) ?> Choose This Worker
          </button>
        </div>
      </div>
    </div>
  </div>
