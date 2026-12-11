// Shared customer worker profile dialog for booking and dashboard.
(function () {
'use strict';
let activeModalWorker = null;
let activeOptions = {};
let requestSequence = 0;
let closeTimer = null;
let returnFocus = null;
let previousOverflow = '';

function escapeWorkerProfileText(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[character]);
}

function openWorkerProfileModal(workerId, worker = null, options = {}) {
    const modal = document.getElementById('workerProfileModal');
    const wid = Number(workerId);
    if (!modal || !Number.isSafeInteger(wid) || wid <= 0) return;

    if (closeTimer !== null) clearTimeout(closeTimer);
    closeTimer = null;
    if (modal.hidden) {
        returnFocus = document.activeElement;
        previousOverflow = document.body.style.overflow;
    }
    const requestId = ++requestSequence;
    activeOptions = options;
    let baseWorker = worker && Number(worker.id) === wid ? worker : null;
    let profileLoaded = !!baseWorker && !options.loadProfile;
    let reviewDetails = null;
    let reviewFailed = false;
    let profileFailed = false;
    const baseUrl = options.baseUrl || '';

    const render = () => {
        if (requestId !== requestSequence || modal.hidden) return;
        activeModalWorker = {
            ...(baseWorker || { id: wid, name: profileFailed ? 'Worker profile unavailable' : 'Loading worker profile…' }),
            ...(reviewDetails || {}),
            recent_reviews: reviewDetails?.recent_reviews ?? null,
            review_breakdown: reviewDetails?.review_breakdown ?? null,
            review_load_failed: reviewFailed,
            profile_load_failed: profileFailed,
            profile_placeholder: !profileLoaded && !profileFailed,
        };
        populateWorkerProfileModal(activeModalWorker, options.categoryId);
        const chooseBtn = document.getElementById('btnWorkerModalSelect');
        if (chooseBtn) chooseBtn.hidden = !baseWorker || typeof options.onChoose !== 'function';
    };

    modal.hidden = false;
    modal.classList.remove('is-closing');
    modal.classList.add('active');
    document.body.style.overflow = 'hidden';
    render();
    modal.querySelector('.worker-modal-close-btn')?.focus();

    if (options.loadProfile || !baseWorker) {
        fetch(`${baseUrl}/api/dss.php?view=profile&worker_id=${wid}`, { cache: 'no-store' })
            .then(async response => {
                if (!response.ok) throw new Error('Profile unavailable');
                const data = await response.json();
                const found = Array.isArray(data.workers) ? data.workers.find(item => Number(item.id) === wid) : null;
                if (!found) throw new Error('Profile unavailable');
                return found;
            })
            .then(found => {
                if (requestId !== requestSequence || modal.hidden) return;
                baseWorker = { ...(baseWorker || {}), ...found };
                profileLoaded = true;
                render();
            })
            .catch(() => {
                if (requestId !== requestSequence || modal.hidden) return;
                profileFailed = true;
                render();
            });
    }

    fetch(`${baseUrl}/api/dss.php?view=reviews&worker_id=${wid}`, { cache: 'no-store' })
        .then(async response => {
            if (!response.ok) throw new Error('Customer feedback unavailable');
            const details = await response.json();
            if (!Array.isArray(details.recent_reviews) || !details.review_breakdown) throw new Error('Customer feedback unavailable');
            return details;
        })
        .then(details => {
            if (requestId !== requestSequence || modal.hidden) return;
            reviewDetails = details;
            render();
        })
        .catch(() => {
            if (requestId !== requestSequence || modal.hidden) return;
            reviewFailed = true;
            render();
        });
}

function closeWorkerProfileModal() {
    const modal = document.getElementById('workerProfileModal');
    if (!modal || modal.hidden) return;
    requestSequence++;
    modal.classList.add('is-closing');
    closeTimer = setTimeout(() => {
        modal.hidden = true;
        modal.classList.remove('active', 'is-closing');
        document.body.style.overflow = previousOverflow;
        if (returnFocus instanceof HTMLElement && returnFocus.isConnected) returnFocus.focus();
        closeTimer = null;
    }, 160);
}

function populateWorkerProfileModal(worker, categoryId) {
    const baseUrl = activeOptions.baseUrl || '';
    const isLoading = !!worker.profile_placeholder;
    const loadStatus = document.getElementById('workerModalLoadStatus');
    if (loadStatus) {
        loadStatus.hidden = !isLoading && !worker.profile_load_failed;
        loadStatus.textContent = isLoading
            ? 'Loading worker profile…'
            : (worker.profile_load_failed ? 'Full profile details could not be loaded. Some information may be incomplete.' : '');
    }

    // Avatar
    const avatarEl = document.getElementById('workerModalAvatar');
    if (avatarEl) {
        if (worker.avatar) {
            const avSrc = /^https?:\/\//i.test(worker.avatar) || worker.avatar.startsWith('/')
                ? worker.avatar
                : (worker.avatar.startsWith('assets/') ? `${baseUrl}/${worker.avatar}` : `${baseUrl}/assets/uploads/avatars/${worker.avatar}`);
            avatarEl.innerHTML = `<img src="${escapeWorkerProfileText(avSrc)}" alt="${escapeWorkerProfileText(worker.name)}" decoding="async">`;
        } else {
            avatarEl.textContent = isLoading ? '…' : (worker.name || 'W').charAt(0).toUpperCase();
        }
    }

    // Name
    const nameEl = document.getElementById('workerModalName');
    if (nameEl) nameEl.textContent = worker.name || 'Worker Profile';

    // Verified badge
    const verifiedEl = document.getElementById('workerModalVerified');
    if (verifiedEl) verifiedEl.style.display = worker.is_verified ? 'inline-flex' : 'none';

    // Status pill
    const statusPill = document.getElementById('workerModalStatusPill');
    const statusText = document.getElementById('workerModalStatusText');
    if (statusPill && statusText) {
        const isOnline = Boolean(worker.is_online || worker.is_available);
        const isBusy = Boolean(worker.is_busy);
        const acceptsAdv = Boolean(worker.accepts_advance_booking ?? 1);
        statusPill.className = 'popup-status-pill ' + (isBusy ? 'badge-busy' : (isOnline ? 'badge-available' : (acceptsAdv ? 'badge-advance' : 'badge-offline')));
        statusText.textContent = isLoading ? (worker.profile_load_failed ? 'Unavailable' : 'Loading availability…') : (worker.status_label || (isBusy ? 'Busy' : (isOnline ? 'Available' : (acceptsAdv ? 'Advance Booking' : 'Unavailable'))));
    }

    // Rating
    const ratingSpan = document.getElementById('workerModalRatingSpan');
    if (ratingSpan) {
        const count = Number(worker.review_count || 0);
        const avg = Number(worker.avg_rating ?? worker.rating ?? 0).toFixed(1);
        ratingSpan.textContent = isLoading ? 'Loading reviews…' : (count > 0 ? `${avg} (${count} review${count === 1 ? '' : 's'})` : 'No reviews yet');
    }

    // Rate calculation
    let currentRate = Number(worker.hourly_rate || 0);
    const catIdNum = Number(categoryId || 0);
    if (catIdNum && Array.isArray(worker.all_skills)) {
        const skill = worker.all_skills.find(s => Number(s.id) === catIdNum);
        if (skill && skill.hourly_rate) currentRate = Number(skill.hourly_rate);
    }
    const minHours = Number(worker.minimum_billable_hours || 1);

    // Stats Grid
    const jobsEl = document.getElementById('workerModalJobs');
    if (jobsEl) jobsEl.textContent = isLoading ? '—' : Number(worker.total_jobs || 0);

    const expEl = document.getElementById('workerModalExp');
    if (expEl) expEl.textContent = isLoading ? '—' : `${Number(worker.experience ?? worker.experience_years ?? 0)} yrs`;

    const rateEl = document.getElementById('workerModalRate');
    if (rateEl) rateEl.textContent = isLoading ? '—' : `₱${currentRate.toFixed(2)}/hr`;

    const minLaborEl = document.getElementById('workerModalMinLabor');
    if (minLaborEl) minLaborEl.textContent = isLoading ? '—' : `₱${(currentRate * minHours).toFixed(2)}`;

    // Bio
    const bioEl = document.getElementById('workerModalBio');
    if (bioEl) {
        bioEl.textContent = worker.profile_load_failed && isLoading
            ? 'Current profile details are unavailable. Open the full profile page to try again.'
            : (isLoading ? 'Loading profile details…' : ((worker.bio && worker.bio.trim()) ? worker.bio.trim() : 'No introduction provided.'));
    }

    // Services Offered
    const servicesList = document.getElementById('workerModalServicesList');
    if (servicesList) {
        servicesList.innerHTML = '';
        const skills = Array.isArray(worker.all_skills) && worker.all_skills.length > 0
            ? worker.all_skills
            : (worker.services_names ? worker.services_names.split(',').map(name => ({ name: name.trim(), hourly_rate: currentRate })) : []);

        if (skills.length > 0) {
            const specificQuote = document.getElementById('workerProfileModal')?.dataset.specificQuote === '1';
            skills.forEach(skill => {
                const chip = document.createElement('span');
                chip.className = 'worker-modal-service-chip';
                let sRate = '';
                if (specificQuote && skill.starting_price !== undefined && Number(skill.starting_price) > 0) {
                    sRate = ` · <span class="chip-rate">From ₱${Number(skill.starting_price).toFixed(2)}/${escapeWorkerProfileText(skill.starting_price_unit || 'Job')}</span>`;
                } else if (!specificQuote && skill.hourly_rate) {
                    sRate = ` · <span class="chip-rate">₱${Number(skill.hourly_rate).toFixed(2)}/hr</span>`;
                }
                chip.innerHTML = `${escapeWorkerProfileText(skill.name)}${sRate}`;
                servicesList.appendChild(chip);
            });
        } else {
            servicesList.innerHTML = `<span style="font-size:0.8rem;color:var(--text-muted)">${isLoading ? 'Loading services…' : 'No eligible services listed.'}</span>`;
        }
    }

    const availabilityNote = document.getElementById('workerModalAvailabilityNote');
    if (availabilityNote) {
        availabilityNote.textContent = isLoading
            ? 'Loading availability details…'
            : ((worker.availability_note && worker.availability_note.trim()) ? worker.availability_note.trim() : 'No availability note provided.');
    }

    const portfolioList = document.getElementById('workerModalPortfolioList');
    if (portfolioList) {
        portfolioList.replaceChildren();
        const portfolio = Array.isArray(worker.portfolio) ? worker.portfolio : null;
        if (portfolio?.length) {
            portfolio.forEach((item, index) => {
                if (typeof item !== 'string' || !/^api\/serve_document\.php\?type=portfolio&id=[1-9]\d*$/.test(item)) return;
                const imageUrl = `${baseUrl}/${item}`;
                const link = document.createElement('a');
                link.className = 'worker-modal-portfolio-item';
                link.href = imageUrl;
                link.target = '_blank';
                link.rel = 'noopener';
                link.setAttribute('aria-label', `Open portfolio image ${index + 1} in a new tab`);
                const image = document.createElement('img');
                image.src = imageUrl;
                image.alt = `Portfolio image ${index + 1}`;
                image.loading = 'lazy';
                image.decoding = 'async';
                link.appendChild(image);
                portfolioList.appendChild(link);
            });
        }
        if (!portfolioList.childElementCount) {
            const empty = document.createElement('p');
            empty.className = 'worker-modal-empty';
            empty.textContent = isLoading ? 'Loading approved portfolio images…' : 'No approved portfolio images available.';
            portfolioList.appendChild(empty);
        }
    }

    // Certifications
    const certsSection = document.getElementById('workerModalCertsSection');
    const certsList = document.getElementById('workerModalCertsList');
    if (certsSection && certsList) {
        certsList.innerHTML = '';
        const certs = Array.isArray(worker.certifications) ? worker.certifications : [];
        if (certs.length > 0) {
            certsSection.style.display = 'flex';
            certs.forEach(cert => {
                const item = document.createElement('div');
                item.className = 'worker-modal-cert-item';
                const certName = cert.name || cert.cert_name || 'Trade Qualification';
                const issuer = cert.issuing_body || 'Accredited';
                item.innerHTML = `<strong>${escapeWorkerProfileText(certName)}</strong><span class="cert-issuer">${escapeWorkerProfileText(issuer)}</span>`;
                certsList.appendChild(item);
            });
        } else {
            certsSection.style.display = 'none';
        }
    }

    // Ratings Breakdown
    const pEl = document.getElementById('workerModalPunctuality');
    const qEl = document.getElementById('workerModalQuality');
    const cEl = document.getElementById('workerModalCommunication');
    const rb = worker.review_breakdown || {};
    if (pEl) pEl.textContent = rb.punctuality ? `${Number(rb.punctuality).toFixed(1)}/5` : '—';
    if (qEl) qEl.textContent = rb.quality ? `${Number(rb.quality).toFixed(1)}/5` : '—';
    if (cEl) cEl.textContent = rb.communication ? `${Number(rb.communication).toFixed(1)}/5` : '—';

    // Recent Reviews List
    const revList = document.getElementById('workerModalReviewsList');
    if (revList) {
        revList.innerHTML = '';
        const revs = Array.isArray(worker.recent_reviews) ? worker.recent_reviews : [];
        if (revs.length > 0) {
            revs.forEach(rev => {
                const rCard = document.createElement('div');
                rCard.className = 'worker-modal-review-card';
                const rDate = rev.created_at ? new Date(rev.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
                const starCount = Math.min(5, Math.max(0, Math.round(Number(rev.rating || 0))));
                const stars = '★'.repeat(starCount) + '☆'.repeat(5 - starCount);
                rCard.innerHTML = `
                    <div class="worker-modal-review-header">
                        <span class="reviewer-name">${escapeWorkerProfileText(rev.customer_name || 'Verified Customer')}</span>
                        <span class="review-date">${rDate}</span>
                    </div>
                    <div style="color:var(--color-primary);font-size:0.82rem;letter-spacing:1px;">${stars}</div>
                    <p class="worker-modal-review-comment">${escapeWorkerProfileText(rev.comment || '')}</p>
                `;
                revList.appendChild(rCard);
            });
        } else if (worker.review_load_failed) {
            revList.innerHTML = `<p style="font-size:0.82rem;color:var(--text-muted);margin:0;">Customer feedback is temporarily unavailable. Open the full profile to view reviews.</p>`;
        } else if (!Array.isArray(worker.recent_reviews)) {
            revList.innerHTML = `<p style="font-size:0.82rem;color:var(--text-muted);margin:0;">Loading customer feedback…</p>`;
        } else {
            revList.innerHTML = `<p style="font-size:0.82rem;color:var(--text-muted);margin:0;">No written customer reviews yet.</p>`;
        }
    }

    // Full Profile Permalink
    const fullProfileLink = document.getElementById('workerModalFullProfileLink');
    if (fullProfileLink) {
        const profileParams = new URLSearchParams({ id: String(worker.id) });
        const serviceIds = Array.isArray(activeOptions.serviceIds)
            ? activeOptions.serviceIds.map(Number).filter(id => Number.isSafeInteger(id) && id > 0)
            : [];
        if (serviceIds.length) profileParams.set('services', serviceIds.join(','));
        else if (catIdNum) profileParams.set('category', String(catIdNum));
        fullProfileLink.href = `${baseUrl}/customer/worker_profile.php?${profileParams.toString()}`;
    }

    // Choose Worker button
    const chooseBtn = document.getElementById('btnWorkerModalSelect');
    if (chooseBtn) {
        chooseBtn.onclick = function() {
            closeWorkerProfileModal();
            if (typeof activeOptions.onChoose === 'function') activeOptions.onChoose(activeModalWorker);
        };
    }
}

window.addEventListener('keydown', function(e) {
    const modal = document.getElementById('workerProfileModal');
    if (!modal || modal.hidden) return;
    if (e.key === 'Escape') { e.preventDefault(); closeWorkerProfileModal(); return; }
    if (e.key !== 'Tab') return;
    const focusables = [...modal.querySelectorAll('a[href], button:not([disabled]):not([hidden]), [tabindex]:not([tabindex="-1"])')]
        .filter(element => element.getClientRects().length > 0);
    if (!focusables.length) return;
    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    if (!modal.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
    else if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
});

window.FixItWorkerProfileModal = { open: openWorkerProfileModal, close: closeWorkerProfileModal };
window.closeWorkerProfileModal = closeWorkerProfileModal;
})();
