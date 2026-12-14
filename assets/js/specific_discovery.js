function formatServiceQuantityLabel(quantity, unit) {
    let quantityText = String(quantity ?? '').trim();
    if (/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/.test(quantityText)) {
        if (/[eE]/.test(quantityText)) {
            quantityText = Number(quantityText).toFixed(12);
        }
        const negative = quantityText.startsWith('-');
        const unsigned = quantityText.replace(/^[+-]/, '');
        const [wholePart = '0', fractionPart = ''] = unsigned.split('.');
        const whole = wholePart.replace(/^0+/, '') || '0';
        const fraction = fractionPart.replace(/0+$/, '');
        quantityText = `${negative && (whole !== '0' || fraction !== '') ? '-' : ''}${whole}${fraction ? `.${fraction}` : ''}`;
    }

    const unitText = String(unit ?? '').trim();
    if (!quantityText || !unitText) {
        return unitText ? `${quantityText} ${unitText}`.trim() : quantityText;
    }

    const unitPlurals = {
        job: 'jobs',
        room: 'rooms',
        unit: 'units',
        hour: 'hours',
        meter: 'meters',
        piece: 'pieces',
        visit: 'visits',
        point: 'points',
        fixture: 'fixtures',
        item: 'items'
    };
    const unitKey = unitText.toLowerCase();
    if (Object.values(unitPlurals).includes(unitKey)) {
        return `${quantityText} ${unitText}`;
    }
    if (Object.prototype.hasOwnProperty.call(unitPlurals, unitKey) && quantityText !== '1') {
        const plural = unitPlurals[unitKey];
        const formattedPlural = unitText === unitText.toUpperCase()
            ? plural.toUpperCase()
            : (unitText === unitText.toLowerCase() ? plural : plural[0].toUpperCase() + plural.slice(1));
        return `${quantityText} ${formattedPlural}`;
    }

    return `${quantityText} ${unitText}`;
}

window.FixItDiscoveryMount = function () {
    const lifecycle = new AbortController();
    const timers = new Set();
    let active = true;
    let eligibilitySequence = 0;
    let discoverySequence = 0;
    const later = (callback, delay) => { const id = setTimeout(() => { timers.delete(id); if (active) callback(); }, delay); timers.add(id); };
    const form = document.getElementById('specificDiscoveryForm');
    const results = document.getElementById('specific-results');
    const mapElement = document.getElementById('specific-map');
    const statusLine = document.getElementById('specific-location-status');
    const noticeBox = document.getElementById('specific-map-notice');
    const latInput = document.getElementById('discoveryLatInput');
    const lngInput = document.getElementById('discoveryLngInput');
    const filterInput = document.getElementById('discoveryFilterInput');
    const selectionSummary = document.getElementById('discoverySelectionSummary');
    const selectedNamesSpan = document.getElementById('discoverySelectedNames');
    const clearBtn = document.getElementById('discoveryClearBtn');
    const toggleDrawerBtn = document.getElementById('toggleServiceDrawerBtn');
    const serviceDrawerBody = document.getElementById('serviceDrawerBody');
    const serviceDrawerShell = document.getElementById('serviceDrawerMotion');
    let serviceDrawerOpen = !!serviceDrawerBody && !serviceDrawerBody.hidden;
    const setServiceDrawerOpen = (open, instant = false) => {
        if (!serviceDrawerBody || !serviceDrawerShell) return;
        serviceDrawerOpen = open;
        if (open) serviceDrawerBody.hidden = false;
        window.FixItDisclosureMotion.setPanelOpen(serviceDrawerShell, open, () => {
            if (!serviceDrawerOpen) serviceDrawerBody.hidden = true;
        }, instant);
        toggleDrawerBtn?.setAttribute('aria-expanded', String(open));
        if (toggleDrawerBtn) toggleDrawerBtn.textContent = open ? 'Hide service choices' : 'Change services';
    };
    document.getElementById('btnDoneSelectingServices')?.addEventListener('click', () => {
        setServiceDrawerOpen(false);
        document.querySelector('.unified-booking-details')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
    const submitForm = document.getElementById('guidedQuotationSubmitForm');

    if (!form || !results || !mapElement) return;

    // Keep the existing submission contract while presenting the booking context
    // before recommendations. Controls moved across the two legacy forms remain
    // explicitly associated with the quotation form.
    const detailsPane = document.getElementById('guidedPane1');
    const workerPane = document.getElementById('guidedPane2');
    const detailsGrid = document.querySelector('#guidedPane2 .guided-details-grid');
    const detailSections = document.createElement('div');
    detailSections.className = 'unified-booking-details';
    detailsPane?.insertBefore(detailSections, document.querySelector('.discovery-view-toggle'));
    const moveForSubmission = (node, parent) => {
        if (!node || !parent) return;
        parent.appendChild(node);
        node.querySelectorAll('input, select, textarea').forEach(control => {
            if (control.name && control.name !== 'visible_scheduling_mode') control.setAttribute('form', 'guidedQuotationSubmitForm');
        });
    };
    const quantitySection = document.getElementById('step2QuantitiesList')?.closest('fieldset');
    const scheduleSection = document.getElementById('step2SchedulingMode')?.closest('fieldset');
    const notesSection = document.getElementById('step2Notes')?.closest('.form-group');
    const photoSection = document.getElementById('step2JobPhoto')?.closest('.form-group');
    const addressSection = document.getElementById('step2Barangay')?.closest('.form-group')?.parentElement;
    const landmarkSection = document.getElementById('step2Landmark')?.closest('.form-group');
    const recipientSection = document.getElementById('step2RecipientType')?.closest('.form-group');
    const recipientFields = document.getElementById('step2OtherRecipientFields');
    const destinationSection = document.getElementById('step3DestMap')?.parentElement;
    const suggestionsButton = document.getElementById('btnFindAppointmentSuggestions');
    const suggestionsList = document.getElementById('step2AppointmentSuggestions');
    const step2Footer = document.querySelector('#guidedPane2 .guided-step-footer');
    const workerComparison = document.querySelector('.guided-split-grid');
    const comparisonToggle = document.querySelector('.discovery-view-toggle');
    const step1Action = document.getElementById('btnFindWorkers');
    if (serviceDrawerShell) serviceDrawerShell.after(detailSections);
    moveForSubmission(quantitySection, detailSections);
    moveForSubmission(recipientSection, detailSections);
    moveForSubmission(recipientFields, detailSections);
    moveForSubmission(addressSection, detailSections);
    moveForSubmission(landmarkSection, detailSections);
    moveForSubmission(destinationSection, detailSections);
    moveForSubmission(scheduleSection, detailSections);
    moveForSubmission(notesSection, detailSections);
    moveForSubmission(photoSection, detailSections);
    const makeGroup = (className, title, nodes) => {
        const group = document.createElement('section');
        group.className = className;
        const heading = document.createElement('h3');
        heading.textContent = title;
        group.appendChild(heading);
        nodes.filter(Boolean).forEach(node => group.appendChild(node));
        detailSections.appendChild(group);
        return group;
    };
    if (quantitySection) { quantitySection.classList.remove('card'); quantitySection.removeAttribute('style'); }
    if (destinationSection) { destinationSection.classList.remove('card'); destinationSection.removeAttribute('style'); }
    makeGroup('unified-recipient', 'Service recipient', [recipientSection, recipientFields]);
    const savedAddress = {
        barangay: document.getElementById('step2Barangay')?.value || '',
        street: document.getElementById('step2Street')?.value || '',
        landmark: document.getElementById('step2Landmark')?.value || '',
        lat: form.dataset.initialLat || '',
        lng: form.dataset.initialLng || '',
    };
    const locationGroup = makeGroup('unified-location', 'Work location', [addressSection, landmarkSection, destinationSection]);
    const locationActions = document.createElement('div');
    locationActions.className = 'unified-location-actions';
    const locationButton = (label, onClick) => {
        const button = document.createElement('button');
        button.type = 'button'; button.className = 'btn btn-ghost btn-sm';
        button.textContent = label; button.addEventListener('click', onClick);
        locationActions.appendChild(button);
        return button;
    };
    const applyDestinationPin = (lat, lng, confirmed, shouldAutofill = false) => {
        const latField = document.getElementById('step2LatInput');
        const lngField = document.getElementById('step2LngInput');
        if (latField) latField.value = String(lat);
        if (lngField) lngField.value = String(lng);
        if (latInput) latInput.value = String(lat);
        if (lngInput) lngInput.value = String(lng);
        const confirmation = document.getElementById('step2PinConfirmed');
        if (confirmation) confirmation.checked = confirmed;
        destMarker?.setLatLng([lat, lng]).setOpacity(1);
        destMap?.setView([lat, lng], 14);
        customerMarker?.setLatLng([lat, lng]).setOpacity(1);
        updateStatusLine(lat, lng, 'Service destination pin');
        relockStepsAfterStep1();
        if (shouldAutofill) destPinAutofill?.lookup(Number(lat), Number(lng));
    };
    const savedButton = locationButton('Use saved address', () => {
        const brgyEl = document.getElementById('step2Barangay');
        brgyEl.value = savedAddress.barangay;
        window.FixItPinAutofill?.syncSelectDisplay?.(brgyEl);
        document.getElementById('step2Street').value = savedAddress.street;
        document.getElementById('step2Landmark').value = savedAddress.landmark;
        applyDestinationPin(savedAddress.lat, savedAddress.lng, true);
        window.FixItToast?.success('Location updated', 'Service destination pin updated.');
    });
    savedButton.disabled = form.dataset.hasSavedPin !== '1';
    locationButton('Enter another address', () => {
        ['step2Barangay', 'step2Street', 'step2Landmark'].forEach(id => { document.getElementById(id).value = ''; });
        window.FixItPinAutofill?.syncSelectDisplay?.(document.getElementById('step2Barangay'));
        destPinAutofill?.cancel();
        ['step2LatInput', 'step2LngInput', 'discoveryLatInput', 'discoveryLngInput'].forEach(id => { document.getElementById(id).value = ''; });
        document.getElementById('step2PinConfirmed').checked = false;
        destMarker?.setOpacity(0);
        customerMarker?.setOpacity(0);
        updateStatusLine(INITIAL_LAT, INITIAL_LNG, 'Choose a new service destination');
        resetScheduleSuggestions();
        relockStepsAfterStep1();
        document.getElementById('step2Barangay')?.focus();
    });
    const currentButton = locationButton('Use current location', () => {
        if (!navigator.geolocation) { showStep2Error('Device location is unavailable. Enter the service address and tap the map.'); return; }
        currentButton.disabled = true;
        navigator.geolocation.getCurrentPosition(position => {
            currentButton.disabled = false;
            const { latitude, longitude } = position.coords;
            if (!isInBacolod(latitude, longitude)) { showStep2Error('Your current location is outside Bacolod City. Enter a service address and tap the map.'); return; }
            ['step2Barangay', 'step2Street'].forEach(id => { document.getElementById(id).value = ''; });
            window.FixItPinAutofill?.syncSelectDisplay?.(document.getElementById('step2Barangay'));
            applyDestinationPin(latitude.toFixed(6), longitude.toFixed(6), true, true);
            document.getElementById('step2Barangay')?.focus();
        }, () => {
            currentButton.disabled = false;
            showStep2Error('Device location could not be read. Enter the service address and tap the map.');
        }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 60000 });
    });
    locationGroup.insertBefore(locationActions, addressSection);
    const specificDateField = document.getElementById('discoveryDateInput')?.closest('.filter-item-wrap');
    const specificTimeField = document.getElementById('discoverySlotInput')?.closest('.filter-item-wrap');
    makeGroup('unified-schedule', 'Preferred schedule', [scheduleSection, specificDateField, specificTimeField]);
    makeGroup('unified-description', 'Job description', [notesSection, photoSection]);
    const step1ActionWrap = step1Action?.closest('.discover-toolbar-cta');
    if (step1ActionWrap) detailSections.after(step1ActionWrap);
    if (step1Action) { step1Action.type = 'button'; step1Action.textContent = 'Find Matching Workers'; }
    if (comparisonToggle && workerComparison && workerPane) {
        workerPane.insertBefore(comparisonToggle, detailsGrid);
        workerPane.insertBefore(workerComparison, detailsGrid);
    }
    if (suggestionsButton && suggestionsList && step2Footer) {
        workerPane.insertBefore(suggestionsButton, comparisonToggle);
        workerPane.insertBefore(suggestionsList, comparisonToggle);
    }
    if (detailsGrid) detailsGrid.hidden = true;
    const nextWorkerAction = document.createElement('button');
    nextWorkerAction.type = 'button';
    nextWorkerAction.id = 'btnContinueToReview';
    nextWorkerAction.className = 'btn btn-primary';
    nextWorkerAction.textContent = 'Review request';
    nextWorkerAction.disabled = true;
    step2Footer?.appendChild(nextWorkerAction);
    if (suggestionsButton) { suggestionsButton.disabled = true; suggestionsButton.hidden = true; }
    const workerBanner = document.getElementById('step2WorkerBanner');
    if (workerBanner) workerBanner.hidden = true;
    const step1Error = document.createElement('div');
    step1Error.id = 'step1ValidationError';
    step1Error.className = 'alert alert-danger';
    step1Error.hidden = true;
    step1Error.setAttribute('role', 'alert');
    detailSections.before(step1Error);

    const parsedDiscoveryConfig = JSON.parse(document.getElementById('discoveryConfig')?.textContent || '{}');
    const boundary = parsedDiscoveryConfig.boundary || [];
    const destPinAutofill = window.FixItPinAutofill?.create({
        barangaySelect: document.getElementById('step2Barangay'),
        streetInput: document.getElementById('step2Street'),
        landmarkInput: document.getElementById('step2Landmark'),
        barangayCoordinates: parsedDiscoveryConfig.barangays || {},
        statusEl: document.getElementById('step2PinAutofillStatus'),
        endpoint: form.dataset.reverseGeocodeUrl || '/api/reverse_geocode.php',
        csrfToken: form.querySelector('input[name="csrf_token"]')?.value || ''
    }) || null;
    const BACOLOD = [10.6765, 122.9509];
    const INITIAL_LAT = Number.parseFloat(form.dataset.initialLat || '') || BACOLOD[0];
    const INITIAL_LNG = Number.parseFloat(form.dataset.initialLng || '') || BACOLOD[1];
    const HAS_SAVED_PIN = form.dataset.hasSavedPin === '1';
    const CUTOVER_ENABLED = form.dataset.cutoverEnabled === '1';
    const WORKER_PROFILE_URL = form.dataset.workerProfileUrl || '';
    const APP_BASE_URL = (form.dataset.api || '').replace(/\/api\/dss\.php(?:\?.*)?$/, '');
    let preselectedWorkerId = Number.parseInt(form.dataset.preselectedWorkerId || '0', 10) || 0;

    let currentStep = 1;
    let map = null;
    let destMap = null;
    let customerMarker = null;
    let destMarker = null;
    let workerLayer = null;
    let selectedWorker = null;
    let lastWorkers = [];
    let workerMarkersById = new Map();
    let step2Eligible = false;
    let suggestionSequence = 0;
    let selectedSuggestionKind = '';
    const discoveryState = {
        schedule: {
            mode: '',
            multiDaySessions: [],
        },
    };

    const svgNS = 'http://www.w3.org/2000/svg';
    function createPinIcon(color, label) {
        if (window.FixItMap?.pinIcon) return window.FixItMap.pinIcon(color);
        if (!window.L) return null;
        const svg = document.createElementNS(svgNS, 'svg');
        svg.setAttribute('width', '28');
        svg.setAttribute('height', '36');
        svg.setAttribute('viewBox', '0 0 28 36');
        const path = document.createElementNS(svgNS, 'path');
        path.setAttribute('d', 'M14 1C7.4 1 2 6.4 2 13c0 8.9 12 21 12 21s12-12.1 12-21C26 6.4 20.6 1 14 1z');
        path.setAttribute('fill', color);
        path.setAttribute('stroke', '#ffffff');
        path.setAttribute('stroke-width', '2');
        const circle = document.createElementNS(svgNS, 'circle');
        circle.setAttribute('cx', '14');
        circle.setAttribute('cy', '13');
        circle.setAttribute('r', '4.5');
        circle.setAttribute('fill', '#ffffff');
        svg.append(path, circle);
        const xml = new XMLSerializer().serializeToString(svg);
        return L.icon({
            iconUrl: 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(xml),
            iconSize: [28, 36],
            iconAnchor: [14, 35],
            popupAnchor: [0, -30],
        });
    }

    function isInBacolod(lat, lng) {
        return window.FixItServiceArea?.contains(lat, lng, boundary) === true;
    }

    function showStep2Error(msg, focusEl) {
        const notice = document.getElementById(currentStep === 1 ? 'step1ValidationError' : 'step2RevalidateNotice');
        if (notice) {
            notice.classList.replace('alert-info', 'alert-danger');
            notice.hidden = false;
            notice.textContent = msg;
            notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        if (focusEl && typeof focusEl.focus === 'function') focusEl.focus();
    }

    function clearPreselectedWorkerFilter(shouldRerun = true) {
        preselectedWorkerId = 0;
        const banner = document.getElementById('preselectedWorkerBanner');
        if (banner) banner.hidden = true;
        try {
            const u = new URL(location.href);
            u.searchParams.delete('worker_id');
            history.replaceState(history.state, '', u.toString());
        } catch { }
        if (shouldRerun && currentStep === 2 && selectedServiceIds().length) runDiscovery();
    }

    function relockStepsAfterStep1() {
        ++discoverySequence;
        ++eligibilitySequence;
        ++suggestionSequence;
        selectedWorker = null;
        step2Eligible = false;
        const workerIdField = document.getElementById('guidedWorkerId');
        if (workerIdField) workerIdField.value = '';
        const requestedAtField = document.getElementById('guidedRequestedAtInput');
        if (requestedAtField) requestedAtField.value = '';
        if (nextWorkerAction) nextWorkerAction.disabled = true;
        if (suggestionsButton) { suggestionsButton.disabled = true; suggestionsButton.hidden = true; }
        if (workerBanner) workerBanner.hidden = true;
        if (lastWorkers.length) {
            lastWorkers = [];
            renderWorkerMarkers([]);
            renderState('Your booking details changed. Find matching workers again to refresh eligibility.');
        }
        [2, 3].forEach(n => {
            const ind = document.getElementById(`stepInd${n}`);
            if (ind) {
                ind.classList.add('is-locked');
                ind.setAttribute('aria-disabled', 'true');
            }
        });
    }

    function selectedServiceCheckboxes() {
        return Array.from(form.querySelectorAll('input[name="services"]:checked'));
    }

    function selectedServiceIds() {
        return selectedServiceCheckboxes().map(cb => Number.parseInt(cb.value, 10)).filter(Boolean);
    }

    function selectedServiceMeta() {
        return selectedServiceCheckboxes().map(cb => {
            const labelSpan = cb.closest('label')?.querySelector('span');
            return {
                id: Number.parseInt(cb.value, 10),
                name: labelSpan ? labelSpan.textContent.trim() : `Service #${cb.value}`,
                unit: cb.dataset.unit || 'Job',
                range: cb.dataset.referenceRange || '',
            };
        });
    }

    function goToStep(step) {
        if (step >= 2 && !selectedServiceIds().length) {
            setNotice('Select at least one specific service first.', 'warning');
            return;
        }
        if (step >= 3 && !selectedWorker) {
            setNotice('Choose an eligible worker from the list or map first.', 'warning');
            return;
        }
        if (step === 3 && currentStep !== 3) {
            if (!step2Eligible) {
                const mode = document.getElementById('step2SchedulingMode')?.value || '';
                showStep2Error(
                    mode === 'multi_day'
                        ? 'Wait for the availability check across all selected work dates before reviewing your request.'
                        : 'Choose a feasible appointment for this worker before reviewing your request.',
                    mode === 'multi_day' ? null : document.getElementById('btnFindAppointmentSuggestions'),
                );
                return;
            }
            if (!validateBookingDetails()) return;
        }
        currentStep = step;
        [1, 2, 3].forEach(n => {
            const pane = document.getElementById(`guidedPane${n}`);
            const ind = document.getElementById(`stepInd${n}`);
            const conn = document.getElementById(`stepConn${n}`);
            if (pane) pane.classList.toggle('active', n === step);
            if (ind) {
                ind.classList.toggle('active', n === step);
                ind.classList.toggle('completed', n < step);
                if (n <= step || selectedWorker) {
                    ind.classList.remove('is-locked');
                    ind.removeAttribute('aria-disabled');
                }
                if (n === step) ind.setAttribute('aria-current', 'step');
                else ind.removeAttribute('aria-current');
            }
            if (conn) conn.classList.toggle('completed', n < step);
        });
        if (step === 1 && map) {
            initDestMap();
            later(() => destMap?.invalidateSize(), 60);
        }
        if (step === 2) {
            later(() => map?.invalidateSize(), 80);
        }
        if (step === 3) {
            populateStep3Review();
        }
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function setNotice(message, type = 'warning') {
        if (!noticeBox) return;
        noticeBox.querySelector('.discovery-input-notice')?.remove();
        if (!message) return;
        const alert = document.createElement('div');
        alert.className = `alert alert-${type} discovery-input-notice`;
        alert.style.marginTop = '.5rem';
        alert.textContent = message;
        noticeBox.appendChild(alert);
    }

    function updateStatusLine(lat, lng, sourceLabel) {
        if (!statusLine) return;
        statusLine.textContent = (sourceLabel || 'Service destination') + ' · Bacolod City. Worker locations are approximate service areas, not live GPS.';
    }

    function updateSelectionSummary() {
        const meta = selectedServiceMeta();
        if (selectionSummary) {
            const strong = selectionSummary.querySelector('strong');
            if (strong) strong.textContent = String(meta.length);
        }
        const selectionNoun = document.getElementById('discoverySelectionNoun');
        if (selectionNoun) selectionNoun.textContent = meta.length === 1 ? 'service selected' : 'services selected';
        if (selectedNamesSpan) {
            selectedNamesSpan.textContent = meta.length
                ? '— ' + meta.slice(0, 3).map(m => m.name).join(', ') + (meta.length > 3 ? ` +${meta.length - 3} more` : '')
                : '';
        }
        if (clearBtn) clearBtn.hidden = meta.length === 0;
    }

    function renderState(message, actionLabel, actionHandler, alternatives = []) {
        const state = document.createElement('div');
        state.className = 'discovery-result-state';
        const p = document.createElement('p');
        p.style.margin = '0 0 .5rem';
        p.textContent = message;
        state.appendChild(p);
        if (actionLabel && actionHandler) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-primary btn-sm';
            btn.textContent = actionLabel;
            btn.addEventListener('click', actionHandler);
            state.appendChild(btn);
        }
        alternatives.forEach((alternative, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-outline btn-sm';
            const first = alternative.sessions?.[0];
            const dateLabel = first ? formatCalendarDate(first.work_date) : 'Suggested schedule';
            button.textContent = `Try schedule ${index + 1}: ${dateLabel} (+${alternative.available_workers} available)`;
            button.addEventListener('click', () => {
                const modeField = document.getElementById('step2SchedulingMode');
                if (modeField) modeField.value = 'multi_day';
                syncSchedulingMode();
                setMultiDayDates(alternative.sessions.map(session => session.work_date), 'Suggested schedule loaded. Review the shifts and apply it to find available workers.');
                const rowsByDate = new Map(multiDayRows().map(row => [row.querySelector('[data-session-date]')?.value || '', row]));
                alternative.sessions.forEach(session => {
                    const row = rowsByDate.get(session.work_date);
                    const [start, end] = row?.querySelectorAll('select') || [];
                    if (start) start.value = session.start_time.slice(0, 5);
                    if (end) end.value = session.end_time.slice(0, 5);
                });
                refreshMultiDayRows(false);
                document.getElementById('schedulePickerTrigger')?.click();
            });
            state.appendChild(button);
        });
        results.replaceChildren(state);
    }

    function syncRequestedAtFromSelection() {
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        const d = document.getElementById('step2DatePicker')?.value || '';
        const t = document.getElementById('step2SlotPicker')?.value || '';
        const requestedAt = document.getElementById('guidedRequestedAtInput');
        if (mode === 'multi_day') {
            if (requestedAt) { requestedAt.value = ''; requestedAt.disabled = true; }
            return;
        }
        if (requestedAt) requestedAt.disabled = false;
        if (requestedAt) requestedAt.value = mode === 'specific' && d && t ? `${d} ${t}:00` : '';
    }

    function manilaToday() {
        const parts = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit',
        }).formatToParts(new Date());
        const value = type => parts.find(part => part.type === type)?.value || '';
        return `${value('year')}-${value('month')}-${value('day')}`;
    }

    function manilaTomorrow() {
        const [year, month, day] = manilaToday().split('-').map(Number);
        return new Date(Date.UTC(year, month - 1, day + 1)).toISOString().slice(0, 10);
    }

    function dateKeyToUtc(dateKey) {
        const [year, month, day] = String(dateKey || '').split('-').map(Number);
        return new Date(Date.UTC(year, month - 1, day));
    }

    function dateKeyFromUtc(date) {
        return date.toISOString().slice(0, 10);
    }

    function monthFromDateKey(dateKey) {
        const date = dateKeyToUtc(dateKey || manilaToday());
        return new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), 1));
    }

    function formatCalendarDate(dateKey) {
        if (!dateKey) return '';
        return new Intl.DateTimeFormat('en-US', {
            weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC',
        }).format(dateKeyToUtc(dateKey));
    }

    function renderMonthCalendar(mount, month, selectedDates, minimumDate, options = {}) {
        if (!mount) return;
        mount.replaceChildren();

        const toolbar = document.createElement('div');
        toolbar.className = 'fx-calendar-toolbar';
        const previous = document.createElement('button');
        previous.type = 'button';
        previous.className = 'btn btn-ghost btn-sm fx-calendar-nav';
        previous.dataset.calendarNav = 'previous';
        previous.textContent = 'Prev';
        previous.setAttribute('aria-label', 'Previous month');
        const monthLabel = document.createElement('strong');
        monthLabel.className = 'fx-calendar-month';
        monthLabel.textContent = new Intl.DateTimeFormat('en-PH', {
            month: 'long', year: 'numeric', timeZone: 'UTC',
        }).format(month);
        const next = document.createElement('button');
        next.type = 'button';
        next.className = 'btn btn-ghost btn-sm fx-calendar-nav';
        next.dataset.calendarNav = 'next';
        next.textContent = 'Next';
        next.setAttribute('aria-label', 'Next month');
        toolbar.append(previous, monthLabel, next);

        const weekdays = document.createElement('div');
        weekdays.className = 'fx-calendar-weekdays';
        ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].forEach(label => {
            const day = document.createElement('span');
            day.textContent = label;
            weekdays.appendChild(day);
        });

        const grid = document.createElement('div');
        grid.className = 'fx-calendar-grid';
        const year = month.getUTCFullYear();
        const monthIndex = month.getUTCMonth();
        const firstWeekday = (new Date(Date.UTC(year, monthIndex, 1)).getUTCDay() + 6) % 7;
        const daysInMonth = new Date(Date.UTC(year, monthIndex + 1, 0)).getUTCDate();
        for (let index = 0; index < firstWeekday; index += 1) {
            const spacer = document.createElement('span');
            spacer.className = 'fx-calendar-empty';
            spacer.setAttribute('aria-hidden', 'true');
            grid.appendChild(spacer);
        }

        const selected = new Set(selectedDates);
        for (let dayNumber = 1; dayNumber <= daysInMonth; dayNumber += 1) {
            const dateKey = dateKeyFromUtc(new Date(Date.UTC(year, monthIndex, dayNumber)));
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'fx-calendar-day';
            button.dataset.date = dateKey;
            button.disabled = dateKey < minimumDate;
            button.setAttribute('aria-pressed', String(selected.has(dateKey)));
            const dateLabel = options.sequence?.has(dateKey)
                ? `Day ${options.sequence.get(dateKey)}, ${formatCalendarDate(dateKey)}`
                : formatCalendarDate(dateKey);
            button.setAttribute('aria-label', options.conflicts?.has(dateKey)
                ? `${dateLabel}, availability conflict`
                : dateLabel);
            const number = document.createElement('span');
            number.className = 'fx-calendar-day-number';
            number.textContent = String(dayNumber);
            button.appendChild(number);
            if (selected.has(dateKey)) {
                button.classList.add('is-selected');
                if (options.sequence?.has(dateKey)) {
                    const badge = document.createElement('span');
                    badge.className = 'fx-calendar-sequence';
                    badge.textContent = `D${options.sequence.get(dateKey)}`;
                    button.appendChild(badge);
                }
            }
            if (options.conflicts?.has(dateKey)) {
                button.classList.add('is-conflict');
                button.title = 'Availability conflict';
            }
            if (dateKey === manilaToday()) button.classList.add('is-today');
            button.addEventListener('click', () => options.onSelect?.(dateKey));
            grid.appendChild(button);
        }

        const monthBody = document.createElement('div');
        monthBody.className = 'fx-calendar-month-body';
        monthBody.append(weekdays, grid);
        previous.addEventListener('click', event => options.onMonthChange?.(-1, event.currentTarget.dataset.calendarNav));
        next.addEventListener('click', event => options.onMonthChange?.(1, event.currentTarget.dataset.calendarNav));
        mount.append(toolbar, monthBody);
    }

    const datePickerDefinitions = [
        { sourceId: 'discoveryDateInput', triggerId: 'discoveryDateInputTrigger', popoverId: 'discoveryDateCalendar' },
        { sourceId: 'step2PreferredDate', triggerId: 'step2PreferredDateTrigger', popoverId: 'step2PreferredDateCalendar' },
        { sourceId: 'step2DatePicker', triggerId: 'step2DatePickerTrigger', popoverId: 'step2DatePickerCalendar' },
    ];
    const datePickerStates = new Map();
    let multiDayCalendarMonth = monthFromDateKey(manilaToday());
    let multiDayConflicts = new Set();

    function syncDatePickerTrigger(sourceId) {
        const source = document.getElementById(sourceId);
        const trigger = document.getElementById(`${sourceId}Trigger`);
        const state = datePickerStates.get(sourceId);
        if (!source || !trigger) return;
        trigger.textContent = source.value ? formatCalendarDate(source.value) : 'Choose a date';
        trigger.setAttribute('aria-label', source.value
            ? `Selected date: ${formatCalendarDate(source.value)}. Change date`
            : 'Choose a date');
        if (state?.popover && !state.popover.hidden) renderDatePicker(sourceId);
        updateSchedulePickerSummary();
    }

    function renderDatePicker(sourceId) {
        const state = datePickerStates.get(sourceId);
        if (!state) return;
        const selectedDate = state.source.value;
        renderMonthCalendar(
            state.popover,
            state.month,
            selectedDate ? [selectedDate] : [],
            manilaToday(),
            {
                onMonthChange: (amount, navigation) => {
                    state.month = new Date(Date.UTC(state.month.getUTCFullYear(), state.month.getUTCMonth() + amount, 1));
                    renderDatePicker(sourceId);
                    state.popover.querySelector(`[data-calendar-nav="${navigation}"]`)?.focus();
                },
                onSelect: dateKey => {
                    state.source.value = dateKey;
                    syncDatePickerTrigger(sourceId);
                    state.source.dispatchEvent(new Event('input', { bubbles: true }));
                    state.source.dispatchEvent(new Event('change', { bubbles: true }));
                    closeDatePicker(sourceId);
                    state.trigger.focus();
                },
            },
        );
    }

    function closeDatePicker(sourceId, returnFocus = false) {
        const state = datePickerStates.get(sourceId);
        if (!state) return;
        state.popover.hidden = true;
        state.trigger.setAttribute('aria-expanded', 'false');
        if (returnFocus) state.trigger.focus();
    }

    function initializeDatePickers() {
        datePickerDefinitions.forEach(definition => {
            const source = document.getElementById(definition.sourceId);
            const trigger = document.getElementById(definition.triggerId);
            const popover = document.getElementById(definition.popoverId);
            if (!source || !trigger || !popover) return;
            const state = { source, trigger, popover, month: monthFromDateKey(source.value || manilaToday()) };
            datePickerStates.set(definition.sourceId, state);
            syncDatePickerTrigger(definition.sourceId);
            trigger.addEventListener('click', () => {
                if (trigger.disabled) return;
                const isOpen = !popover.hidden;
                datePickerDefinitions.forEach(item => closeDatePicker(item.sourceId));
                if (isOpen) return;
                state.month = monthFromDateKey(source.value || manilaToday());
                popover.hidden = false;
                trigger.setAttribute('aria-expanded', 'true');
                renderDatePicker(definition.sourceId);
                if (source.value) popover.querySelector(`[data-date="${source.value}"]`)?.focus();
                else popover.querySelector('.fx-calendar-day:not(:disabled)')?.focus();
            }, { signal: lifecycle.signal });
            source.addEventListener('input', () => syncDatePickerTrigger(definition.sourceId), { signal: lifecycle.signal });
            source.addEventListener('change', () => syncDatePickerTrigger(definition.sourceId), { signal: lifecycle.signal });
            popover.addEventListener('keydown', event => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    closeDatePicker(definition.sourceId, true);
                }
            }, { signal: lifecycle.signal });
        });
        document.addEventListener('click', event => {
            datePickerDefinitions.forEach(definition => {
                const state = datePickerStates.get(definition.sourceId);
                if (state && !state.source.closest('[data-date-control]')?.contains(event.target)) {
                    closeDatePicker(definition.sourceId);
                }
            });
        }, { signal: lifecycle.signal });
    }

    function multiDayRows() {
        return Array.from(document.querySelectorAll('#guidedMultiDayRows [data-multiday-row]'));
    }

    function selectedMultiDayDates() {
        return multiDayRows()
            .map(row => row.querySelector('[data-session-date]')?.value || '')
            .filter(Boolean)
            .sort();
    }

    function renderMultiDayCalendar() {
        const sequence = new Map(selectedMultiDayDates().map((date, index) => [date, index + 1]));
        renderMonthCalendar(
            document.getElementById('guidedMultiDayCalendar'),
            multiDayCalendarMonth,
            Array.from(sequence.keys()),
            manilaTomorrow(),
            {
                sequence,
                conflicts: multiDayConflicts,
                onMonthChange: (amount, navigation) => {
                    multiDayCalendarMonth = new Date(Date.UTC(
                        multiDayCalendarMonth.getUTCFullYear(),
                        multiDayCalendarMonth.getUTCMonth() + amount,
                        1,
                    ));
                    renderMultiDayCalendar();
                    document.querySelector(`#guidedMultiDayCalendar [data-calendar-nav="${navigation}"]`)?.focus();
                },
                onSelect: dateKey => toggleMultiDayDate(dateKey),
            },
        );
    }

    function multiDayTimeOptions() {
        const options = [];
        for (let minutes = 8 * 60; minutes <= 22 * 60; minutes += 30) {
            const hour = String(Math.floor(minutes / 60)).padStart(2, '0');
            const minute = String(minutes % 60).padStart(2, '0');
            const value = `${hour}:${minute}`;
            const parsed = new Date(`1970-01-01T${value}:00+08:00`);
            options.push({
                value,
                label: new Intl.DateTimeFormat('en-PH', {
                    timeZone: 'Asia/Manila', hour: '2-digit', minute: '2-digit',
                }).format(parsed),
            });
        }
        return options;
    }

    let multiDayRowSequence = 0;

    function createMultiDayRow(session = {}) {
        const rows = document.getElementById('guidedMultiDayRows');
        if (!rows) return;
        const index = ++multiDayRowSequence;
        const row = document.createElement('section');
        row.className = 'guided-multiday-session';
        row.dataset.multidayRow = '';

        const head = document.createElement('div');
        head.className = 'guided-multiday-session-head';
        const title = document.createElement('h4');
        title.className = 'guided-multiday-day-label';
        title.dataset.dayLabel = '';
        const dateLabel = document.createElement('time');
        dateLabel.dataset.dayDate = '';
        const hours = document.createElement('span');
        hours.className = 'guided-multiday-hours';
        hours.dataset.hoursBadge = '';
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn btn-ghost btn-sm guided-multiday-remove';
        remove.setAttribute('aria-label', 'Remove work date');
        remove.title = 'Remove work date';
        const removeIcon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        removeIcon.setAttribute('viewBox', '0 0 24 24');
        removeIcon.setAttribute('width', '16');
        removeIcon.setAttribute('height', '16');
        removeIcon.setAttribute('fill', 'none');
        removeIcon.setAttribute('stroke', 'currentColor');
        removeIcon.setAttribute('stroke-width', '1.8');
        removeIcon.setAttribute('stroke-linecap', 'round');
        removeIcon.setAttribute('stroke-linejoin', 'round');
        removeIcon.setAttribute('aria-hidden', 'true');
        removeIcon.setAttribute('focusable', 'false');
        const removePath = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        removePath.setAttribute('d', 'M4 7h16M9 7V4h6v3M7 7l1 13h8l1-13M10 11v5M14 11v5');
        removeIcon.appendChild(removePath);
        const removeText = document.createElement('span');
        removeText.className = 'sr-only';
        removeText.textContent = 'Remove work date';
        remove.append(removeIcon, removeText);
        remove.addEventListener('click', () => {
            const date = row.querySelector('[data-session-date]')?.value;
            if (date) toggleMultiDayDate(date);
        }, { signal: lifecycle.signal });
        head.append(title, dateLabel, hours, remove);

        const controls = document.createElement('div');
        controls.className = 'guided-multiday-session-controls';
        const addControl = (labelText, kind, initialValue) => {
            const group = document.createElement('div');
            group.className = 'form-group';
            const label = document.createElement('label');
            const id = `guidedMultiDay${kind}${index}`;
            label.htmlFor = id;
            label.textContent = labelText;
            const control = document.createElement('select');
            const placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = 'Choose time';
            control.appendChild(placeholder);
            multiDayTimeOptions().forEach(option => {
                const item = document.createElement('option');
                item.value = option.value;
                item.textContent = option.label;
                control.appendChild(item);
            });
            control.value = initialValue || '';
            control.id = id;
            control.classList.add('form-control');
            control.addEventListener('change', () => refreshMultiDayRows(true), { signal: lifecycle.signal });
            group.append(label, control);
            return { group, control };
        };
        const dateControl = document.createElement('input');
        dateControl.type = 'hidden';
        dateControl.id = `guidedMultiDayDate${index}`;
        dateControl.value = session.work_date || '';
        dateControl.dataset.sessionDate = '';
        const startControl = addControl('Shift starts', 'Start', session.start_time?.slice(0, 5));
        const endControl = addControl('Shift ends', 'End', session.end_time?.slice(0, 5));
        controls.append(startControl.group, endControl.group);
        row.append(dateControl, head, controls);
        rows.appendChild(row);
    }

    function setMultiDayDates(dateKeys, statusMessage = '') {
        const rowsContainer = document.getElementById('guidedMultiDayRows');
        if (!rowsContainer) return;
        const previousSessions = new Map(multiDayRows().map(row => {
            const date = row.querySelector('[data-session-date]')?.value || '';
            const [start, end] = row.querySelectorAll('select');
            return [date, { work_date: date, start_time: start?.value || '', end_time: end?.value || '' }];
        }));
        const dates = Array.from(new Set(dateKeys))
            .filter(date => date >= manilaTomorrow())
            .sort()
            .slice(0, 7);
        rowsContainer.replaceChildren();
        dates.forEach(date => createMultiDayRow(previousSessions.get(date) || { work_date: date }));
        multiDayConflicts = new Set(Array.from(multiDayConflicts).filter(date => dates.includes(date)));
        const status = document.getElementById('guidedMultiDayCalendarStatus');
        if (status) status.textContent = statusMessage || 'Select at least two future work dates.';
        refreshMultiDayRows(true);
    }

    function toggleMultiDayDate(dateKey) {
        const dates = selectedMultiDayDates();
        const status = document.getElementById('guidedMultiDayCalendarStatus');
        if (dates.includes(dateKey)) {
            if (dates.length <= 2) {
                if (status) status.textContent = 'Keep at least two dates selected. Use Reset to clear the schedule.';
                return;
            }
            multiDayConflicts.delete(dateKey);
            setMultiDayDates(dates.filter(date => date !== dateKey), `${formatCalendarDate(dateKey)} removed from the schedule.`);
            return;
        }
        if (dates.length >= 7) {
            if (status) status.textContent = 'A project can include no more than seven work dates.';
            window.FixItToast?.warning('Schedule limit reached', 'Maximum of 7 work days allowed per project.');
            return;
        }
        setMultiDayDates([...dates, dateKey], `${formatCalendarDate(dateKey)} added. Set its daily shift on the right.`);
    }

    function readMultiDaySessions() {
        const rows = multiDayRows();
        const sessions = [];
        let error = '';
        let errorControl = null;
        const dates = new Set();
        for (const row of rows) {
            const date = row.querySelector('[data-session-date]');
            const selects = row.querySelectorAll('select');
            const start = selects[0];
            const end = selects[1];
            const dateValue = date?.value || '';
            const startValue = start?.value || '';
            const endValue = end?.value || '';
            if (!dateValue || !startValue || !endValue) {
                if (!error) {
                    error = 'Set a start and end time for every selected work date.';
                    errorControl = !startValue ? start : end;
                }
                continue;
            }
            if (dateValue < manilaTomorrow()) {
                error = 'Choose a future date for every work session.';
                errorControl = null;
            } else if (dates.has(dateValue)) {
                error = 'Choose each work date only once.';
                errorControl = null;
            } else {
                dates.add(dateValue);
            }
            const [startHour, startMinute] = startValue.split(':').map(Number);
            const [endHour, endMinute] = endValue.split(':').map(Number);
            const durationMinutes = (endHour * 60 + endMinute) - (startHour * 60 + startMinute);
            if (!error && (durationMinutes < 60 || durationMinutes > 720)) {
                error = 'Each work day must be between 1 and 12 hours.';
                errorControl = end;
            }
            sessions.push({
                work_date: dateValue,
                start_time: `${startValue}:00`,
                end_time: `${endValue}:00`,
                duration_minutes: durationMinutes,
            });
        }
        if (!error && (rows.length < 2 || rows.length > 7)) {
            error = 'Choose between 2 and 7 work dates.';
        }
        sessions.sort((a, b) => a.work_date.localeCompare(b.work_date));
        return { sessions, error, errorControl };
    }

    function normalizeMultiDaySessions(sessions) {
        if (!Array.isArray(sessions)) return [];
        return sessions.map(session => ({
            work_date: String(session?.work_date || ''),
            start_time: String(session?.start_time || '').slice(0, 8),
            end_time: String(session?.end_time || '').slice(0, 8),
        })).sort((first, second) => first.work_date.localeCompare(second.work_date));
    }

    function validateCommittedMultiDaySessions(sessions) {
        const normalized = normalizeMultiDaySessions(sessions);
        if (normalized.length < 2 || normalized.length > 7) {
            return { sessions: [], error: 'Choose between 2 and 7 work dates.' };
        }

        const seenDates = new Set();
        for (const session of normalized) {
            const date = session.work_date;
            const dateParts = date.split('-').map(Number);
            const isValidDate = /^\d{4}-\d{2}-\d{2}$/.test(date)
                && dateKeyFromUtc(new Date(Date.UTC(dateParts[0], dateParts[1] - 1, dateParts[2]))) === date;
            const startMatch = /^([01]\d|2[0-3]):([0-5]\d)(?::00)?$/.exec(session.start_time);
            const endMatch = /^([01]\d|2[0-3]):([0-5]\d)(?::00)?$/.exec(session.end_time);
            if (!isValidDate || date < manilaTomorrow()) {
                return { sessions: [], error: 'Choose a future date for every work session.' };
            }
            if (seenDates.has(date)) {
                return { sessions: [], error: 'Choose each work date only once.' };
            }
            seenDates.add(date);
            if (!startMatch || !endMatch || Number(startMatch[2]) % 30 !== 0 || Number(endMatch[2]) % 30 !== 0) {
                return { sessions: [], error: 'Choose start and end times on a 30-minute boundary.' };
            }
            const startMinutes = Number(startMatch[1]) * 60 + Number(startMatch[2]);
            const endMinutes = Number(endMatch[1]) * 60 + Number(endMatch[2]);
            const durationMinutes = endMinutes - startMinutes;
            if (durationMinutes < 60 || durationMinutes > 720) {
                return { sessions: [], error: 'Each work day must be between 1 and 12 hours.' };
            }
        }
        return { sessions: normalized, error: '' };
    }

    function readCommittedMultiDaySessions() {
        let sessions = discoveryState.schedule.multiDaySessions;
        if (!Array.isArray(sessions) || !sessions.length) {
            const hiddenValue = document.getElementById('guidedMultiDaySessionsInput')?.value || '';
            try {
                sessions = hiddenValue ? JSON.parse(hiddenValue) : [];
            } catch {
                sessions = [];
            }
        }
        return validateCommittedMultiDaySessions(sessions);
    }

    function currentMultiDaySessionsMatchCommitted() {
        const current = readMultiDaySessions();
        const committed = readCommittedMultiDaySessions();
        return !current.error
            && !committed.error
            && JSON.stringify(normalizeMultiDaySessions(current.sessions)) === JSON.stringify(committed.sessions);
    }

    function getCurrentCommittedMultiDaySessions() {
        const current = readMultiDaySessions();
        if (current.error) return current;
        const committed = readCommittedMultiDaySessions();
        if (committed.error) {
            return { sessions: [], error: 'Apply your multi-day schedule before continuing.', errorControl: null };
        }
        if (JSON.stringify(normalizeMultiDaySessions(current.sessions)) !== JSON.stringify(committed.sessions)) {
            return { sessions: [], error: 'Apply your multi-day schedule before continuing.', errorControl: null };
        }
        return {
            sessions: sessionsWithDurations(committed.sessions),
            payload: committed.sessions,
            error: '',
            errorControl: null,
        };
    }

    function sessionsWithDurations(sessions) {
        return normalizeMultiDaySessions(sessions).map(session => {
            const [startHour, startMinute] = session.start_time.split(':').map(Number);
            const [endHour, endMinute] = session.end_time.split(':').map(Number);
            return {
                ...session,
                duration_minutes: (endHour * 60 + endMinute) - (startHour * 60 + startMinute),
            };
        });
    }

    function refreshMultiDayRows(revalidate = false) {
        const rowContainer = document.getElementById('guidedMultiDayRows');
        const rows = multiDayRows().sort((first, second) => {
            const firstDate = first.querySelector('[data-session-date]')?.value || '9999-12-31';
            const secondDate = second.querySelector('[data-session-date]')?.value || '9999-12-31';
            return firstDate.localeCompare(secondDate);
        });
        rows.forEach(row => rowContainer?.appendChild(row));
        const addButton = document.getElementById('btnAddMultiDaySession');
        const summary = document.getElementById('guidedMultiDaySummary');
        const hidden = document.getElementById('guidedMultiDaySessionsInput');
        let totalMinutes = 0;
        rows.forEach((row, index) => {
            const date = row.querySelector('[data-session-date]');
            const dateValue = date?.value || '';
            row.querySelector('[data-day-label]').textContent = `Day ${index + 1}`;
            row.querySelector('[data-day-date]').textContent = formatCalendarDate(dateValue);
            row.querySelector('[data-day-date]').dateTime = dateValue;
            const removeButton = row.querySelector('.guided-multiday-remove');
            removeButton.disabled = rows.length <= 2;
            removeButton.setAttribute('aria-label', `Remove Day ${index + 1} (${formatCalendarDate(dateValue)})`);
            removeButton.title = `Remove Day ${index + 1}`;
            const [start, end] = row.querySelectorAll('select');
            const startMinutes = start.value ? start.value.split(':').reduce((n, part) => n * 60 + Number(part), 0) : 0;
            const endMinutes = end.value ? end.value.split(':').reduce((n, part) => n * 60 + Number(part), 0) : 0;
            const duration = endMinutes - startMinutes;
            const badge = row.querySelector('[data-hours-badge]');
            badge.textContent = duration > 0 ? `${(duration / 60).toFixed(1)} hrs` : 'Set shift';
            if (duration > 0) totalMinutes += duration;
            row.classList.toggle('is-conflict', multiDayConflicts.has(dateValue));
            row.classList.remove('is-invalid');
            [start, end].forEach(field => field?.removeAttribute('aria-invalid'));
        });
        if (addButton) addButton.disabled = rows.length >= 7;
        if (summary) summary.textContent = `${rows.length} of 7 Days Selected - ${(totalMinutes / 60).toFixed(1)} Total Hours`;
        updateSchedulePickerSummary();
        updateStep2ScheduleContext();
        const parsed = readMultiDaySessions();
        const committed = readCommittedMultiDaySessions();
        const isCommitted = !parsed.error
            && !committed.error
            && JSON.stringify(normalizeMultiDaySessions(parsed.sessions)) === JSON.stringify(committed.sessions);
        if (hidden) {
            hidden.value = isCommitted ? JSON.stringify(committed.sessions) : '';
            hidden.disabled = document.getElementById('step2SchedulingMode')?.value !== 'multi_day' || !isCommitted;
        }
        renderMultiDayCalendar();
        if (document.getElementById('step2SchedulingMode')?.value === 'multi_day') {
            syncPreferredAt();
            if (revalidate && selectedWorker) revalidateStep2Schedule();
        }
    }

    function highlightMultiDayConflicts(conflicts) {
        multiDayConflicts = new Set((Array.isArray(conflicts) ? conflicts : []).map(item => item.work_date));
        multiDayRows().forEach(row => {
            const date = row.querySelector('[data-session-date]');
            const isConflict = multiDayConflicts.has(date?.value);
            row.classList.toggle('is-conflict', isConflict);
        });
        renderMultiDayCalendar();
    }

    function syncPreferredAt() {
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        const prefInput = document.getElementById('guidedPreferredAtInput');
        const requestedAt = document.getElementById('guidedRequestedAtInput');
        if (mode === 'multi_day') {
            if (prefInput) { prefInput.value = ''; prefInput.disabled = true; }
            if (requestedAt) { requestedAt.value = ''; requestedAt.disabled = true; }
            return;
        }
        if (prefInput) prefInput.disabled = false;
        if (requestedAt) requestedAt.disabled = false;
        const d = document.getElementById('step2DatePicker')?.value || '';
        const t = document.getElementById('step2SlotPicker')?.value || '';
        if (prefInput) prefInput.value = d && t ? `${d} ${t}:00` : '';
    }

    function resetScheduleSuggestions(message = '') {
        ++suggestionSequence;
        selectedSuggestionKind = '';
        const date = document.getElementById('step2DatePicker');
        const slot = document.getElementById('step2SlotPicker');
        if (date) date.value = '';
        syncDatePickerTrigger('step2DatePicker');
        if (slot) slot.value = '';
        const preferredAt = document.getElementById('guidedPreferredAtInput');
        const requestedAt = document.getElementById('guidedRequestedAtInput');
        if (preferredAt) preferredAt.value = '';
        if (requestedAt) requestedAt.value = '';
        step2Eligible = false;
        if (nextWorkerAction) nextWorkerAction.disabled = true;
        const list = document.getElementById('step2AppointmentSuggestions');
        if (list) {
            list.replaceChildren();
            list.hidden = !message;
            if (message) list.textContent = message;
        }
        const notice = document.getElementById('step2RevalidateNotice');
        if (notice) {
            notice.hidden = !message;
            notice.textContent = message;
        }
    }

    function formatScheduleClock(value) {
        if (!value) return '';
        const [hour, minute] = value.split(':').map(Number);
        if (!Number.isFinite(hour) || !Number.isFinite(minute)) return '';
        return new Intl.DateTimeFormat('en-US', {
            hour: 'numeric', minute: '2-digit', timeZone: 'UTC',
        }).format(new Date(Date.UTC(2020, 0, 1, hour, minute)));
    }

    function updateSchedulePickerSummary() {
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        const summary = document.getElementById('schedulePickerSummary');
        const dates = document.getElementById('schedulePickerDates');
        if (!summary || !dates) return;

        if (mode === 'multi_day') {
            const multiSummary = document.getElementById('guidedMultiDaySummary')?.textContent || '0 of 7 Days Selected - 0.0 Total Hours';
            summary.textContent = multiSummary.replace(' of 7 Days Selected', ' Days Selected').replace(' - ', ' · ');
            const sessions = multiDayRows()
                .sort((first, second) => (first.querySelector('[data-session-date]')?.value || '').localeCompare(second.querySelector('[data-session-date]')?.value || ''))
                .map((row, index) => {
                    const date = row.querySelector('[data-session-date]')?.value || '';
                    const [start, end] = row.querySelectorAll('select');
                    const shift = start?.value && end?.value ? ` · ${formatScheduleClock(start.value)}–${formatScheduleClock(end.value)}` : '';
                    return date ? `Day ${index + 1} · ${formatCalendarDate(date)}${shift}` : '';
                })
                .filter(Boolean);
            dates.textContent = sessions.length ? sessions.join('  |  ') : 'Select 2 to 7 future work dates.';
            return;
        }

        if (mode === 'specific') {
            const date = document.getElementById('step2DatePicker')?.value || '';
            const slot = document.getElementById('step2SlotPicker')?.value || '';
            summary.textContent = 'Specific Date & Time';
            dates.textContent = date
                ? `${formatCalendarDate(date)}${slot ? ` · ${formatScheduleClock(slot)}` : ' · Choose a start time.'}`
                : 'Choose a date and 30-minute start time.';
            return;
        }

        if (mode === 'preferred_period') {
            const date = document.getElementById('step2PreferredDate')?.value || '';
            const period = document.getElementById('step2PreferredPeriod');
            summary.textContent = 'Flexible Schedule';
            dates.textContent = date
                ? `${formatCalendarDate(date)} · ${period?.selectedOptions?.[0]?.textContent?.trim() || 'Any time'}`
                : 'Choose a preferred date and time of day.';
            return;
        }

        summary.textContent = mode === 'next_available' ? 'Earliest Available' : 'Choose a schedule to continue';
        dates.textContent = mode === 'next_available'
            ? 'Find the soonest open slot; no appointment is reserved yet.'
            : 'Your selected dates and times will appear here.';
    }

    function updateStep2ScheduleContext() {
        const chip = document.getElementById('fxSummaryScheduleChip');
        if (!chip) return;
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        if (!mode) {
            chip.hidden = true;
            chip.textContent = '';
            return;
        }

        chip.hidden = false;
        if (mode === 'multi_day') {
            const result = readCommittedMultiDaySessions();
            if (result.error || !currentMultiDaySessionsMatchCommitted()) {
                chip.textContent = 'Multi-Day Project: Apply your schedule';
                return;
            }
            const totalMinutes = sessionsWithDurations(result.sessions)
                .reduce((total, session) => total + session.duration_minutes, 0);
            chip.textContent = `Multi-Day Project: ${result.sessions.length} Days (${(totalMinutes / 60).toFixed(1)} hrs)`;
            return;
        }

        const labels = {
            specific: 'Specific Date & Time',
            preferred_period: 'Flexible Schedule',
            next_available: 'Earliest Available',
        };
        chip.textContent = labels[mode] || 'Schedule selected';
    }

    function openSchedulePicker(message = '', focusTarget = null) {
        const dialog = document.getElementById('schedulePickerModal');
        const error = document.getElementById('schedulePickerError');
        if (error) {
            error.textContent = message;
            error.hidden = !message;
        }
        if (!dialog) return;
        if (!dialog.open) dialog.showModal();
        requestAnimationFrame(() => {
            const mode = document.getElementById('step2SchedulingMode')?.value || '';
            const defaultTarget = mode === 'multi_day'
                ? document.querySelector('#guidedMultiDayCalendar .fx-calendar-day:not(:disabled)') || document.getElementById('btnAddMultiDaySession')
                : mode === 'preferred_period'
                    ? document.getElementById('step2PreferredDateTrigger')
                    : mode === 'specific'
                        ? document.getElementById('step2DatePickerTrigger')
                        : document.querySelector('[data-schedule-picker-mode="next_available"]');
            (focusTarget || defaultTarget || document.getElementById('schedulePickerApply'))?.focus?.();
        });
    }

    function closeSchedulePicker(returnFocus = false) {
        const dialog = document.getElementById('schedulePickerModal');
        if (dialog?.open) dialog.close();
        if (returnFocus) document.getElementById('schedulePickerTrigger')?.focus();
    }

    function showSchedulePickerError(message, focusTarget = null) {
        openSchedulePicker(message, focusTarget);
    }

    function syncSpecificDiscoveryInputs() {
        const date = document.getElementById('step2DatePicker');
        const slot = document.getElementById('step2SlotPicker');
        const discoveryDate = document.getElementById('discoveryDateInput');
        const discoverySlot = document.getElementById('discoverySlotInput');
        if (discoveryDate && date) {
            discoveryDate.value = date.value;
            syncDatePickerTrigger('discoveryDateInput');
        }
        if (discoverySlot && slot) discoverySlot.value = slot.value;
        updateSchedulePickerSummary();
    }

    function applySchedulePicker() {
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        const modeField = document.getElementById('step2SchedulingMode');
        const specificDate = document.getElementById('step2DatePicker');
        const specificSlot = document.getElementById('step2SlotPicker');
        const preferredDate = document.getElementById('step2PreferredDate');
        let error = '';
        let focusTarget = null;

        if (!mode) {
            error = 'Choose a scheduling preference.';
            focusTarget = document.querySelector('[data-schedule-picker-mode="specific"]');
        } else if (mode === 'specific') {
            if (!specificDate?.value || specificDate.value < manilaToday()) {
                error = 'Choose a current or future appointment date.';
                focusTarget = document.getElementById('step2DatePickerTrigger');
            } else if (!specificSlot?.value) {
                error = 'Choose a 30-minute start time.';
                focusTarget = specificSlot;
            }
        } else if (mode === 'preferred_period' && (!preferredDate?.value || preferredDate.value < manilaToday())) {
            error = 'Choose a current or future date for your flexible appointment.';
            focusTarget = document.getElementById('step2PreferredDateTrigger');
        } else if (mode === 'multi_day') {
            const parsed = readMultiDaySessions();
            if (selectedMultiDayDates().length < 2) {
                const message = 'Select at least 2 work dates for a multi-day project.';
                showSchedulePickerError(message, document.getElementById('guidedMultiDayCalendar'));
                window.FixItToast?.warning('More dates required', message);
                return;
            }
            const validated = parsed.error
                ? { sessions: [], error: parsed.error }
                : validateCommittedMultiDaySessions(parsed.sessions);
            if (validated.error) {
                error = validated.error;
                focusTarget = parsed.errorControl;
                parsed.errorControl?.setAttribute('aria-invalid', 'true');
                parsed.errorControl?.closest('[data-multiday-row]')?.classList.add('is-invalid');
            } else {
                discoveryState.schedule.multiDaySessions = validated.sessions;
                const sessionsInput = document.getElementById('guidedMultiDaySessionsInput');
                if (sessionsInput) {
                    sessionsInput.disabled = false;
                    sessionsInput.value = JSON.stringify(validated.sessions);
                }
            }
        }

        if (error) {
            showSchedulePickerError(error, focusTarget);
            return;
        }

        if (modeField) modeField.value = mode;
        if (mode === 'multi_day') {
            discoveryState.schedule.mode = 'multi_day';
            document.querySelectorAll('input[name="visible_scheduling_mode"]').forEach(radio => {
                radio.checked = radio.value === 'multi_day';
            });
        }
        syncSchedulingMode();
        if (mode === 'specific') {
            syncSpecificDiscoveryInputs();
        }

        const errorBox = document.getElementById('schedulePickerError');
        if (errorBox) { errorBox.hidden = true; errorBox.textContent = ''; }
        syncPreferredAt();
        syncRequestedAtFromSelection();
        updateSchedulePickerSummary();
        updateStep2ScheduleContext();
        closeSchedulePicker(true);
        if (mode === 'multi_day') {
            window.FixItToast?.success('Schedule updated', `Multi-day schedule applied (${selectedMultiDayDates().length} work days).`);
        } else {
            window.FixItToast?.success('Schedule updated', 'Preferred schedule updated.');
        }
        if (mode === 'multi_day' && currentStep >= 2 && selectedServiceIds().length) {
            const revalidateNotice = document.getElementById('step2RevalidateNotice');
            if (selectedWorker && revalidateNotice) {
                revalidateNotice.className = 'alert alert-info';
                revalidateNotice.hidden = false;
                revalidateNotice.textContent = 'Your schedule changed, so the previous worker selection was cleared. Choose a worker again after availability is checked for every selected date.';
            }
            selectedWorker = null;
            step2Eligible = false;
            const workerIdField = document.getElementById('guidedWorkerId');
            if (workerIdField) workerIdField.value = '';
            if (nextWorkerAction) nextWorkerAction.disabled = true;
            if (workerBanner) workerBanner.hidden = true;
            runDiscovery();
        }
    }

    function syncSchedulingMode(clearSelection = false) {
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        discoveryState.schedule.mode = mode;
        document.querySelectorAll('input[name="visible_scheduling_mode"]').forEach(radio => { radio.checked = radio.value === mode; });
        document.querySelectorAll('[data-schedule-picker-mode]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.schedulePickerMode === mode));
        });
        const preferredFields = document.getElementById('step2PreferredPeriodFields');
        const preferredDate = document.getElementById('step2PreferredDate');
        const preferredDateTrigger = document.getElementById('step2PreferredDateTrigger');
        const preferredPeriod = document.getElementById('step2PreferredPeriod');
        const date = document.getElementById('step2DatePicker');
        const dateTrigger = document.getElementById('step2DatePickerTrigger');
        const slot = document.getElementById('step2SlotPicker');
        const help = document.getElementById('step2SchedulingHelp');
        const specificRow = document.getElementById('step2SpecificDateTimeRow');
        const multiDayFields = document.getElementById('step2MultiDayFields');
        const multiDayInput = document.getElementById('guidedMultiDaySessionsInput');
        const multiDayButton = document.getElementById('btnFindAppointmentSuggestions');
        const flexible = mode !== 'specific';

        document.getElementById('discoveryDateInput')?.closest('.filter-item-wrap')?.setAttribute('hidden', '');
        document.getElementById('discoverySlotInput')?.closest('.filter-item-wrap')?.setAttribute('hidden', '');

        if (specificRow) specificRow.hidden = mode !== 'specific';
        if (preferredFields) preferredFields.hidden = mode !== 'preferred_period';
        if (multiDayFields) multiDayFields.hidden = mode !== 'multi_day';
        const soonestHelp = document.getElementById('schedulePickerSoonestHelp');
        if (soonestHelp) soonestHelp.hidden = mode !== 'next_available';
        if (multiDayInput) {
            const matchesCommitted = currentMultiDaySessionsMatchCommitted();
            multiDayInput.disabled = mode !== 'multi_day' || !matchesCommitted;
            if (mode === 'multi_day' && matchesCommitted) {
                multiDayInput.value = JSON.stringify(readCommittedMultiDaySessions().sessions);
            } else if (mode !== 'multi_day') {
                multiDayInput.value = '';
            }
        }
        if (multiDayButton) multiDayButton.hidden = mode === 'multi_day';
        if (preferredDate) preferredDate.disabled = mode !== 'preferred_period';
        if (preferredPeriod) preferredPeriod.disabled = mode !== 'preferred_period';
        if (date) date.disabled = flexible;
        if (slot) slot.disabled = flexible;
        if (preferredDateTrigger) preferredDateTrigger.disabled = mode !== 'preferred_period';
        if (dateTrigger) dateTrigger.disabled = flexible;
        if (preferredDateTrigger?.disabled) closeDatePicker('step2PreferredDate');
        if (dateTrigger?.disabled) closeDatePicker('step2DatePicker');
        if (help) {
            help.textContent = !mode
                ? 'Choose how you would like to schedule. Your preference is not a reservation.'
                : mode === 'specific'
                    ? 'Choose a preferred date and 30-minute start time. We’ll check the worker’s full appointment availability.'
                    : mode === 'preferred_period'
                        ? 'Choose your preferred date and time of day, then review the suggested appointment times.'
                        : mode === 'multi_day'
                            ? 'Set 2 to 7 separate future work dates and daily shifts. Availability is checked for every session.'
                            : 'Automatically finds the soonest open slot (as early as 1 hour from now for online workers). No appointment is reserved until you accept a quotation.';
        }
        syncRequestedAtFromSelection();
        syncPreferredAt();
        if (clearSelection) resetScheduleSuggestions();
        if (clearSelection && mode === 'next_available' && selectedWorker) {
            findAppointmentSuggestions();
        }
        if (clearSelection && mode === 'multi_day' && selectedWorker) {
            refreshMultiDayRows();
            revalidateStep2Schedule();
        }
        if (preferredDate) syncDatePickerTrigger('step2PreferredDate');
        updateSchedulePickerSummary();
        updateStep2ScheduleContext();
    }

    function selectSuggestedAppointment(suggestion, buttons) {
        const parts = suggestion.scheduled_at.split(' ');
        const date = document.getElementById('step2DatePicker');
        const slot = document.getElementById('step2SlotPicker');
        if (!date || !slot || parts.length !== 2) return;
        date.value = parts[0];
        syncDatePickerTrigger('step2DatePicker');
        slot.value = parts[1].slice(0, 5);
        selectedSuggestionKind = suggestion.kind || '';
        syncPreferredAt();
        if ((document.getElementById('step2SchedulingMode')?.value || 'specific') !== 'specific') {
            const requestedAt = document.getElementById('guidedRequestedAtInput');
            if (requestedAt) requestedAt.value = '';
        } else if (!document.getElementById('guidedRequestedAtInput')?.value) {
            syncRequestedAtFromSelection();
        }
        buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.scheduledAt === suggestion.scheduled_at)));
        revalidateStep2Schedule();
    }

    async function findAppointmentSuggestions() {
        const mode = document.getElementById('step2SchedulingMode')?.value || 'specific';
        const preferredDate = document.getElementById('step2PreferredDate')?.value || '';
        const preferredPeriod = document.getElementById('step2PreferredPeriod')?.value || 'anytime';
        const date = document.getElementById('step2DatePicker')?.value || '';
        const slot = document.getElementById('step2SlotPicker')?.value || '';
        const list = document.getElementById('step2AppointmentSuggestions');
        const button = document.getElementById('btnFindAppointmentSuggestions');
        if (!selectedWorker || !list) return;
        if (mode === 'multi_day') {
            await revalidateStep2Schedule();
            return;
        }
        if (mode === 'specific' && (!date || !slot)) {
            showSchedulePickerError('Choose the specific date and time you prefer before searching.', document.getElementById(!date ? 'step2DatePickerTrigger' : 'step2SlotPicker'));
            return;
        }
        if (mode === 'preferred_period' && !preferredDate) {
            showSchedulePickerError('Choose a preferred date before searching.', document.getElementById('step2PreferredDateTrigger'));
            return;
        }

        const sequence = ++suggestionSequence;
        const notice = document.getElementById('step2RevalidateNotice');
        const requestedAt = mode === 'specific' ? `${date} ${slot}:00` : '';
        step2Eligible = false;
        const requestedInput = document.getElementById('guidedRequestedAtInput');
        if (requestedInput) requestedInput.value = requestedAt;
        list.replaceChildren();
        list.hidden = false;
        list.textContent = 'Checking this worker’s schedule…';
        if (notice) { notice.hidden = true; notice.textContent = ''; }
        if (button) { button.disabled = true; button.setAttribute('aria-busy', 'true'); }
        try {
            const body = new URLSearchParams({
                worker_id: String(selectedWorker.id),
                duration_minutes: '120',
                scheduling_mode: mode,
                preferred_date: mode === 'preferred_period' ? preferredDate : '',
                preferred_period: mode === 'preferred_period' ? preferredPeriod : '',
                preferred_at: requestedAt,
            });
            const response = await fetch(submitForm?.dataset.suggestionsUrl || '', {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                body,
                signal: lifecycle.signal,
            });
            const data = await response.json().catch(() => ({}));
            if (!active || sequence !== suggestionSequence) return;
            if (!response.ok || !data.success) throw new Error(data.error || 'Could not load appointment suggestions.');

            const preferred = Array.isArray(data.preferred) ? data.preferred : [];
            const alternatives = Array.isArray(data.alternatives) ? data.alternatives : [];
            const choices = [
                ...preferred.map(item => ({ ...item, kind: 'preferred' })),
                ...alternatives.map(item => ({ ...item, kind: 'alternative' })),
            ];
            list.replaceChildren();
            const intro = document.createElement('p');
            intro.className = 'guided-schedule-help';
            intro.textContent = data.preferred_unavailable
                ? 'Your preferred time is unavailable. These alternatives are clearly labeled; choose one to continue.'
                : mode === 'next_available'
                    ? 'Choose the next eligible appointment or another available time.'
                    : 'Choose the requested time or another available time.';
            list.appendChild(intro);
            if (!choices.length) {
                const empty = document.createElement('p');
                empty.textContent = 'No eligible appointment times were found. Try another preference or check again later.';
                list.appendChild(empty);
                step2Eligible = false;
                if (button) { button.hidden = false; button.disabled = false; }
                return;
            }
            const buttons = [];
            choices.forEach((choice, index) => {
                const option = document.createElement('button');
                option.type = 'button';
                option.className = 'guided-suggestion-option';
                option.dataset.scheduledAt = choice.scheduled_at;
                option.setAttribute('aria-pressed', 'false');
                const label = document.createElement('strong');
                label.textContent = choice.kind === 'alternative' ? 'Alternative' : (mode === 'next_available' ? 'Earliest available' : 'Preferred');
                const time = document.createElement('span');
                time.textContent = choice.label;
                option.append(label, time);
                option.addEventListener('click', () => selectSuggestedAppointment(choice, buttons));
                buttons.push(option);
                list.appendChild(option);
                if (index === 0 && choice.kind === 'preferred') selectSuggestedAppointment(choice, buttons);
            });
        } catch (error) {
            if (!active || sequence !== suggestionSequence || error?.name === 'AbortError') return;
            list.replaceChildren();
            list.hidden = false;
            list.textContent = error.message || 'Appointment suggestions are temporarily unavailable. Please try again.';
            step2Eligible = false;
            if (button) button.hidden = false;
        } finally {
            if (button && sequence === suggestionSequence) { button.disabled = false; button.removeAttribute('aria-busy'); }
        }
    }

    function resolveServiceName(sp) {
        if (sp.service_name) return sp.service_name;
        if (sp.name) return sp.name;
        const match = selectedServiceMeta().find(m => m.id === Number(sp.service_id));
        return match ? match.name : `Service #${sp.service_id || ''}`;
    }

    function renderQuantities() {
        const qtyList = document.getElementById('step2QuantitiesList');
        if (!qtyList) return;
        const existing = {};
        qtyList.querySelectorAll('input[name^="quantities["]').forEach(input => { existing[input.name] = input.value; });
        qtyList.replaceChildren();
        selectedServiceMeta().forEach(service => {
            const row = document.createElement('div');
            row.className = 'guided-qty-row';
            const label = document.createElement('label');
            label.textContent = service.name;
            const amount = document.createElement('input');
            amount.type = 'number';
            amount.min = '1';
            amount.max = '99';
            amount.required = true;
            amount.className = 'form-control';
            amount.name = `quantities[${service.id}]`;
            amount.id = `serviceQuantity${service.id}`;
            amount.setAttribute('form', 'guidedQuotationSubmitForm');
            amount.value = existing[amount.name] || '1';
            label.htmlFor = amount.id;
            const unit = document.createElement('span');
            unit.textContent = service.unit;
            row.append(label, amount, unit);
            qtyList.appendChild(row);
        });
        const fieldset = qtyList.closest('fieldset');
        if (fieldset) fieldset.hidden = selectedServiceIds().length === 0;
    }

    function selectWorkerForBooking(worker, scrollToSchedule = true) {
        ++eligibilitySequence;
        selectedWorker = worker;
        const widInput = document.getElementById('guidedWorkerId');
        const svcsInput = document.getElementById('guidedServicesInput');
        if (widInput) widInput.value = String(Number(worker.id));
        if (svcsInput) {
            svcsInput.name = svcsInput.dataset.field || 'services';
            svcsInput.value = selectedServiceIds().join(',');
        }

        const d1 = document.getElementById('discoveryDateInput')?.value || '';
        const s1 = document.getElementById('discoverySlotInput')?.value || '';
        const d2 = document.getElementById('step2DatePicker');
        const s2 = document.getElementById('step2SlotPicker');
        if (d2 && d1) {
            d2.value = d1;
            syncDatePickerTrigger('step2DatePicker');
        }
        if (s2 && s1) s2.value = s1;
        syncSchedulingMode();
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        syncPreferredAt();
        syncRequestedAtFromSelection();

        // Sync comparison pin to destination pin
        const cLat = latInput?.value || '';
        const cLng = lngInput?.value || '';
        const dLat = document.getElementById('step2LatInput');
        const dLng = document.getElementById('step2LngInput');
        if (dLat) dLat.value = cLat;
        if (dLng) dLng.value = cLng;

        const banner = document.getElementById('step2WorkerBanner');
        if (banner) {
            banner.hidden = false;
            const pricesSummary = Array.isArray(worker.starting_prices)
                ? worker.starting_prices.map(p => `${resolveServiceName(p)}: ₱${Number(p.starting_price).toFixed(2)}/${p.starting_price_unit}`).join(' · ')
                : '';
            banner.innerHTML = '';
            banner.appendChild(FixItMap.workerPortrait(worker));
            const strong = document.createElement('strong');
            strong.textContent = worker.name;
            banner.appendChild(strong);
            if (pricesSummary) {
                const span = document.createElement('span');
                span.style.marginLeft = '.5rem';
                span.textContent = `— Starting at ${pricesSummary}`;
                banner.appendChild(span);
            }
        }

        renderQuantities();

        step2Eligible = false;
        if (suggestionsButton) { suggestionsButton.disabled = true; suggestionsButton.hidden = true; }
        const notice = document.getElementById('step2RevalidateNotice');
        if (notice) { notice.hidden = true; notice.textContent = ''; }

        results.querySelectorAll('.guided-worker-card').forEach(c => {
            const selected = Number(c.dataset.workerId) === Number(worker.id);
            c.classList.toggle('is-selected', selected);
            c.setAttribute('aria-label', `${c.querySelector('.guided-worker-name')?.textContent || 'Worker'}${selected ? ', selected' : ''}`);
            const button = c.querySelector('.js-select-worker-btn');
            if (button) {
                button.textContent = selected ? 'Selected worker' : 'Select worker';
                button.setAttribute('aria-pressed', String(selected));
            }
        });
        workerMarkersById.forEach((marker, id) => {
            marker.getElement()?.classList.toggle('is-selected', Number(id) === Number(worker.id));
        });

        revalidateStep2Schedule();
        if (mode === 'preferred_period' || mode === 'next_available') {
            later(findAppointmentSuggestions, 0);
        } else if (mode === 'specific' && d2?.value && s2?.value) {
            // A direct feasible request is authoritative immediately. The suggestion
            // control remains available only for unavailable alternatives.
            suggestionsButton.disabled = false;
        }
        if (scrollToSchedule) workerPane?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    async function revalidateStep2Schedule() {
        const sequence = ++eligibilitySequence;
        const workerId = selectedWorker?.id;
        syncPreferredAt();
        if (!selectedWorker) return;
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        const notice = document.getElementById('step2RevalidateNotice');
        if (mode === 'multi_day') {
            step2Eligible = false;
            if (nextWorkerAction) nextWorkerAction.disabled = true;
            const availability = document.getElementById('step2MultiDayAvailability');
            const parsed = getCurrentCommittedMultiDaySessions();
            const hidden = document.getElementById('guidedMultiDaySessionsInput');
            if (hidden) {
                hidden.value = parsed.error ? '' : JSON.stringify(parsed.payload);
                hidden.disabled = Boolean(parsed.error);
            }
            if (parsed.error) {
                highlightMultiDayConflicts([]);
                if (availability) {
                    availability.className = 'alert alert-danger guided-multiday-availability';
                    availability.hidden = false;
                    availability.textContent = parsed.error;
                }
                if (notice) {
                    notice.classList.replace('alert-info', 'alert-danger');
                    notice.hidden = false;
                    notice.textContent = parsed.error;
                }
                return;
            }

            const body = new URLSearchParams({
                worker_id: String(selectedWorker.id),
                services: selectedServiceIds().join(','),
                sessions: JSON.stringify(parsed.payload),
            });
            if (availability) {
                availability.className = 'alert alert-info guided-multiday-availability';
                availability.hidden = false;
                availability.textContent = 'Checking this worker across every selected work date…';
            }
            if (notice) {
                notice.classList.replace('alert-danger', 'alert-info');
                notice.hidden = false;
                notice.textContent = 'Checking worker eligibility across all work dates…';
            }
            try {
                const response = await fetch(submitForm?.dataset.multidayAvailabilityUrl || '', {
                    method: 'POST',
                    body,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                    signal: lifecycle.signal,
                });
                const data = await response.json().catch(() => ({}));
                if (!active || sequence !== eligibilitySequence || workerId !== selectedWorker?.id) return;
                highlightMultiDayConflicts(data.conflicts);
                if (!response.ok || !data.available) {
                    const message = data.error || 'This worker is not available across all selected work dates.';
                    if (availability) {
                        availability.className = 'alert alert-danger guided-multiday-availability';
                        availability.hidden = false;
                        availability.textContent = message;
                    }
                    if (notice) {
                        notice.classList.replace('alert-info', 'alert-danger');
                        notice.hidden = false;
                        notice.textContent = message;
                    }
                    if (Array.isArray(data.conflicts) && data.conflicts.length) {
                        window.FixItToast?.warning('Schedule conflict', "One or more selected dates conflict with this worker's schedule.");
                    }
                    return;
                }
                step2Eligible = true;
                if (nextWorkerAction) nextWorkerAction.disabled = false;
                const message = `${selectedWorker.name} is available for all ${data.total_days} work dates (${Number(data.total_hours).toFixed(1)} total hours).`;
                if (availability) {
                    availability.className = 'alert alert-info guided-multiday-availability';
                    availability.hidden = false;
                    availability.textContent = message;
                }
                if (notice) {
                    notice.classList.replace('alert-danger', 'alert-info');
                    notice.hidden = false;
                    notice.textContent = message;
                }
            } catch (error) {
                if (!active || sequence !== eligibilitySequence) return;
                window.FixItToast?.show({
                    type: 'error',
                    title: 'Unable to save changes',
                    message: 'Unable to save changes. Check your connection and try again.',
                    duration: 8000,
                    action: { label: 'Retry', onClick: () => revalidateStep2Schedule() },
                });
                if (notice) {
                    notice.classList.replace('alert-info', 'alert-danger');
                    notice.hidden = false;
                    notice.textContent = 'Could not verify every work date. Check your connection and try again.';
                }
                if (availability) {
                    availability.className = 'alert alert-danger guided-multiday-availability';
                    availability.hidden = false;
                    availability.textContent = 'Availability could not be checked. Try again.';
                }
            }
            return;
        }
        const d = document.getElementById('step2DatePicker')?.value || '';
        const t = document.getElementById('step2SlotPicker')?.value || '';
        step2Eligible = false;
        if (nextWorkerAction) nextWorkerAction.disabled = true;
        if (!d || !t) return;
        if (notice) { notice.classList.replace('alert-danger', 'alert-info'); notice.hidden = false; notice.textContent = 'Checking worker eligibility for this appointment…'; }

        const params = new URLSearchParams({
            services: selectedServiceIds().join(','),
            date: d,
            slot: t,
        });
        const location = new URLSearchParams({
            lat: document.getElementById('step2LatInput')?.value || '',
            lng: document.getElementById('step2LngInput')?.value || '',
        });
        try {
            const resp = await fetch(`${form.dataset.api}?${params.toString()}`, {
                method: 'POST', body: location, signal: lifecycle.signal,
                headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            });
            const data = await resp.json().catch(() => ({}));
            if (!active || sequence !== eligibilitySequence || workerId !== selectedWorker?.id) return;
            const workers = Array.isArray(data.workers)
                ? data.workers.filter(worker => worker.is_available || worker.accepts_advance_booking)
                : [];
            const match = workers.find(w => Number(w.id) === Number(selectedWorker.id));
            if (!resp.ok || !match) {
                step2Eligible = false;
                if (nextWorkerAction) nextWorkerAction.disabled = true;
                if (suggestionsButton) {
                    suggestionsButton.disabled = false;
                    suggestionsButton.hidden = false;
                }
                if (notice) {
                    notice.classList.replace('alert-info', 'alert-danger');
                    notice.hidden = false;
                    notice.textContent = `${selectedWorker.name} is not available or qualified for ${d} at ${t}. Choose a different slot or return to Step 1 to pick another worker.`;
                }
                later(findAppointmentSuggestions, 0);
            } else {
                step2Eligible = true;
                if (nextWorkerAction) nextWorkerAction.disabled = false;
                if (suggestionsButton) {
                    suggestionsButton.hidden = true;
                    suggestionsButton.disabled = true;
                }
                if (notice) {
                    notice.classList.replace('alert-danger', 'alert-info');
                    notice.hidden = false;
                    notice.textContent = `${selectedWorker.name} is available for ${d} at ${t}.`;
                }
            }
        } catch (err) {
            if (!active || sequence !== eligibilitySequence) return;
            step2Eligible = false;
            if (notice) { notice.classList.replace('alert-info', 'alert-danger'); notice.hidden = false; notice.textContent = 'Could not verify worker eligibility. Check your connection and choose the appointment again to retry.'; }
        }
    }

    function populateStep3Review() {
        const appointmentLabel = value => {
            const parsed = new Date(String(value).replace(' ', 'T') + '+08:00');
            return Number.isNaN(parsed.getTime()) ? value : new Intl.DateTimeFormat('en-PH', {
                timeZone: 'Asia/Manila', weekday: 'short', month: 'short', day: 'numeric',
                year: 'numeric', hour: 'numeric', minute: '2-digit'
            }).format(parsed);
        };
        const svcBox = document.getElementById('step3ReviewServices');
        const workerBox = document.getElementById('step3ReviewWorker');
        const schedBox = document.getElementById('step3ReviewSchedule');
        const destinationBox = document.getElementById('step3ReviewDestination');
        const notesBox = document.getElementById('step3ReviewNotes');

        if (svcBox) {
            svcBox.replaceChildren();
            selectedServiceMeta().forEach(m => {
                const qty = submitForm?.querySelector(`input[name="quantities[${m.id}]"]`)?.value || '1';
                const p = document.createElement('p');
                p.style.margin = '0 0 .35rem';
                p.style.fontSize = '.9rem';
                p.textContent = `${m.name} × ${formatServiceQuantityLabel(qty, m.unit)}`;
                svcBox.appendChild(p);
            });
        }
        if (workerBox && selectedWorker) {
            workerBox.replaceChildren();
            const nameP = document.createElement('p');
            nameP.style.margin = '0 0 .35rem';
            nameP.style.fontWeight = '700';
            nameP.textContent = selectedWorker.name;
            workerBox.appendChild(nameP);
            (selectedWorker.starting_prices || []).forEach(sp => {
                const spP = document.createElement('p');
                spP.style.margin = '0 0 .25rem';
                spP.style.fontSize = '.85rem';
                spP.textContent = `${resolveServiceName(sp)}: From ₱${Number(sp.starting_price).toFixed(2)} / ${sp.starting_price_unit}`;
                workerBox.appendChild(spP);
            });
        }
        if (schedBox) {
            schedBox.replaceChildren();
            const pref = document.getElementById('guidedPreferredAtInput')?.value || 'Not set';
            const mode = document.getElementById('step2SchedulingMode')?.value || 'specific';
            const preferredDate = document.getElementById('step2PreferredDate')?.value || '';
            const preferredPeriod = document.getElementById('step2PreferredPeriod')?.selectedOptions?.[0]?.textContent || '';
            const brgy = document.getElementById('step2Barangay')?.value || '';
            const street = document.getElementById('step2Street')?.value || '';
            const landmark = document.getElementById('step2Landmark')?.value || '';
            const recType = document.getElementById('step2RecipientType')?.value === 'adult'
                ? `${document.getElementById('step2RecipientName')?.value || 'Someone else'} (${document.getElementById('step2RecipientPhone')?.value || ''})`
                : 'Myself';
            const committedSessions = mode === 'multi_day'
                ? sessionsWithDurations(readCommittedMultiDaySessions().sessions)
                : [];
            const preference = mode === 'multi_day'
                ? `Preference: multi-day project (${committedSessions.length} work dates)`
                : mode === 'specific'
                ? `Preference: specific date and time (${appointmentLabel(document.getElementById('guidedRequestedAtInput')?.value || pref)})`
                : mode === 'preferred_period'
                    ? `Preference: ${preferredDate}, ${preferredPeriod.toLowerCase()}`
                    : 'Preference: next available appointment';
            const lines = [preference];
            if (mode === 'multi_day') {
                const sessions = committedSessions;
                const totalHours = sessions.reduce((sum, session) => sum + Number(session.duration_minutes || 0), 0) / 60;
                const summary = document.createElement('p');
                summary.style.margin = '0 0 .35rem';
                summary.style.fontWeight = '700';
                summary.textContent = `Multi-Day Project • ${sessions.length} Days (${totalHours.toFixed(1)} hrs total)`;
                schedBox.appendChild(summary);
                sessions.forEach((session, index) => {
                    const date = new Date(`${session.work_date}T12:00:00+08:00`);
                    const formattedDate = new Intl.DateTimeFormat('en-PH', {
                        timeZone: 'Asia/Manila', weekday: 'short', month: 'short', day: 'numeric', year: 'numeric',
                    }).format(date);
                    const formatTime = value => new Intl.DateTimeFormat('en-PH', {
                        timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit',
                    }).format(new Date(`1970-01-01T${value.slice(0, 5)}:00+08:00`));
                    const line = document.createElement('p');
                    line.style.margin = '0 0 .3rem';
                    line.style.fontSize = '.86rem';
                    line.textContent = `Day ${index + 1} · ${formattedDate} · ${formatTime(session.start_time)}–${formatTime(session.end_time)} · ${(session.duration_minutes / 60).toFixed(1)} hrs`;
                    schedBox.appendChild(line);
                });
            } else {
                lines.push(`Proposed appointment (not reserved): ${appointmentLabel(pref)}${selectedSuggestionKind === 'alternative' ? ' (alternative)' : ''}`);
            }
            lines.forEach(txt => {
                const p = document.createElement('p');
                p.style.margin = '0 0 .3rem';
                p.style.fontSize = '.86rem';
                p.textContent = txt;
                schedBox.appendChild(p);
            });
        }
        if (destinationBox) {
            destinationBox.replaceChildren();
            [`${street}, ${landmark}, ${brgy}, Bacolod City`, `Service recipient: ${recType}`].forEach(text => {
                const line = document.createElement('p');
                line.style.margin = '0 0 .3rem';
                line.style.fontSize = '.86rem';
                line.textContent = text;
                destinationBox.appendChild(line);
            });
        }
        if (notesBox) {
            notesBox.textContent = document.getElementById('step2Notes')?.value || '';
        }
        const photoSummary = document.getElementById('step3ReviewPhoto');
        const photoInput = document.getElementById('step2JobPhoto');
        if (photoSummary) {
            const file = photoInput?.files?.[0];
            if (file) {
                const kb = file.size / 1024;
                const sz = kb >= 1024 ? (kb / 1024).toFixed(2) + ' MB' : Math.max(1, Math.round(kb)) + ' KB';
                photoSummary.textContent = `Attached photo: ${file.name} (${sz})`;
                photoSummary.hidden = false;
            } else {
                photoSummary.textContent = '';
                photoSummary.hidden = true;
            }
        }
    }

    function highlightWorker(workerId, active) {
        results.querySelectorAll('.guided-worker-card').forEach(c => {
            if (Number(c.dataset.workerId) === Number(workerId)) {
                c.classList.toggle('is-highlighted', active);
            }
        });
        const marker = workerMarkersById.get(Number(workerId));
        if (marker) {
            const el = marker.getElement();
            if (el) el.classList.toggle('is-map-active', active);
        }
    }

    function workerStatus(worker) {
        return worker.is_available ? 'Online' : 'Offline / Advance Booking';
    }

    function workerProfileHref(workerId) {
        const params = new URLSearchParams({ id: String(Number(workerId)) });
        const services = selectedServiceIds();
        if (services.length) params.set('services', services.join(','));
        return `${WORKER_PROFILE_URL}?${params.toString()}`;
    }

    function openWorkerProfile(worker) {
        if (!WORKER_PROFILE_URL) return;
        if (!window.FixItWorkerProfileModal) {
            window.location.href = workerProfileHref(worker.id);
            return;
        }
        window.FixItWorkerProfileModal.open(Number(worker.id), worker, {
            baseUrl: APP_BASE_URL,
            serviceIds: selectedServiceIds(),
            loadProfile: true,
            onChoose: selectedWorkerProfile => selectWorkerForBooking(selectedWorkerProfile),
        });
    }

    function workerRating(worker) {
        const count = Number(worker.review_count || 0);
        return count && worker.avg_rating != null
            ? `★ ${Number(worker.avg_rating).toFixed(1)} (${count} ${count === 1 ? 'review' : 'reviews'})`
            : 'No reviews yet';
    }

    function workerDistance(worker) {
        return worker.distance_km !== null && worker.distance_km !== undefined && Number.isFinite(Number(worker.distance_km))
            ? `${Number(worker.distance_km).toFixed(2)} km away (approx.)`
            : 'Distance unavailable';
    }

    function renderWorkerCards(workers) {
        lastWorkers = workers;
        if (!workers.length) {
            if (preselectedWorkerId > 0) {
                renderState(
                    'The pre-selected worker does not qualify for every selected service or schedule.',
                    'Show all qualified workers',
                    () => clearPreselectedWorkerFilter(true)
                );
            } else {
                renderState(
                    'No worker matched every selected service and the requested schedule at this location. Your selections remain saved.',
                    'Edit services or schedule',
                    () => goToStep(1)
                );
            }
            return;
        }
        const frag = document.createDocumentFragment();
        const heading = document.createElement('p');
        heading.style.margin = '0 0 .65rem';
        heading.style.fontWeight = '600';
        heading.style.fontSize = '.92rem';
        heading.textContent = `${workers.length} eligible worker${workers.length === 1 ? '' : 's'} · Choose one to continue`;
        frag.appendChild(heading);

        const list = document.createElement('div');
        list.className = 'discovery-results-list';

        workers.forEach((w, idx) => {
            const rank = idx + 1;
            const card = document.createElement('article');
            card.className = 'guided-worker-card';
            card.dataset.workerId = String(w.id);
            if (idx >= 3) card.hidden = true;

            const header = document.createElement('div');
            header.className = 'guided-worker-header';

            const identity = document.createElement('div');
            identity.className = 'guided-worker-identity';
            const portrait = FixItMap.workerPortrait(w);
            const titleWrap = document.createElement('div');
            const nameEl = document.createElement('h3');
            nameEl.className = 'guided-worker-name';
            nameEl.textContent = w.name;
            const metaEl = document.createElement('p');
            metaEl.className = 'guided-worker-meta';
            metaEl.textContent = `${workerRating(w)} · ${workerDistance(w)}`;
            titleWrap.append(nameEl, metaEl);
            identity.append(portrait, titleWrap);

            const qualBadge = document.createElement('span');
            qualBadge.className = 'badge badge-success';
            qualBadge.style.fontSize = '.72rem';
            qualBadge.textContent = 'Verified';
            header.append(identity, qualBadge);

            const selectionStatus = document.createElement('span');
            selectionStatus.className = 'guided-worker-selection-status';
            selectionStatus.textContent = 'Selected for your request';
            card.appendChild(selectionStatus);

            const scheduleLine = document.createElement('p');
            scheduleLine.className = 'guided-worker-schedule';
            const status = document.createElement('span');
            status.className = 'guided-worker-status' + (w.is_available ? '' : ' is-advance');
            status.textContent = workerStatus(w);
            const schedule = document.createElement('span');
            schedule.textContent = ` · ${w.schedule_status || 'Check appointment times'}`;
            scheduleLine.append(status, schedule);


            const reasons = Array.isArray(w.match_reasons)
                ? w.match_reasons.filter(reason => typeof reason === 'string' && reason.trim())
                : [];
            let matchReasonsDisclosure = null;
            let matchStrip = null;
            if (reasons.length) {
                matchStrip = document.createElement('p');
                matchStrip.className = 'fx-dss-match-strip';
                matchStrip.textContent = reasons.slice(0, 2).join(' · ');
                matchReasonsDisclosure = document.createElement('details');
                matchReasonsDisclosure.className = 'guided-worker-match-reasons';
                const summary = document.createElement('summary');
                summary.textContent = 'Why this match?';
                const reasonList = document.createElement('ul');
                reasons.forEach(reason => {
                    const item = document.createElement('li');
                    item.textContent = reason;
                    reasonList.appendChild(item);
                });
                matchReasonsDisclosure.append(summary, reasonList);
            }

            const pricesBox = document.createElement('div');
            pricesBox.className = 'guided-worker-prices';
            (w.starting_prices || []).forEach(sp => {
                const row = document.createElement('div');
                row.className = 'guided-worker-price-row';
                const sLabel = document.createElement('span');
                sLabel.textContent = resolveServiceName(sp);
                const pLabel = document.createElement('strong');
                pLabel.textContent = `From ₱${Number(sp.starting_price).toFixed(2)} / ${sp.starting_price_unit}`;
                row.append(sLabel, pLabel);
                pricesBox.appendChild(row);
            });

            const actions = document.createElement('div');
            actions.className = 'guided-worker-actions';
            const selectBtn = document.createElement('button');
            selectBtn.type = 'button';
            selectBtn.className = 'btn btn-primary btn-sm js-select-worker-btn';
            selectBtn.textContent = CUTOVER_ENABLED ? 'Select worker' : 'View profile';
            selectBtn.addEventListener('click', () => {
                if (CUTOVER_ENABLED) selectWorkerForBooking(w);
                else openWorkerProfile(w);
            });
            actions.appendChild(selectBtn);

            if (WORKER_PROFILE_URL && CUTOVER_ENABLED) {
                const profileLink = document.createElement('a');
                profileLink.className = 'btn btn-ghost btn-sm';
                profileLink.href = workerProfileHref(w.id);
                profileLink.target = '_blank';
                profileLink.rel = 'noopener';
                profileLink.textContent = 'View profile';
                profileLink.addEventListener('click', event => {
                    event.preventDefault();
                    event.stopPropagation();
                    openWorkerProfile(w);
                });
                actions.appendChild(profileLink);
            }

            card.addEventListener('click', () => highlightWorker(w.id, true));
            card.addEventListener('focusin', () => highlightWorker(w.id, true));
            card.addEventListener('mouseenter', () => highlightWorker(w.id, true));
            card.addEventListener('mouseleave', () => highlightWorker(w.id, false));

            card.append(header, scheduleLine);
            if (matchStrip) card.appendChild(matchStrip);
            if (matchReasonsDisclosure) card.appendChild(matchReasonsDisclosure);
            card.append(pricesBox, actions);
            list.appendChild(card);
        });

        frag.appendChild(list);
        if (workers.length > 3) {
            const more = document.createElement('button');
            more.type = 'button';
            more.className = 'btn btn-ghost btn-sm';
            more.textContent = `Show ${workers.length - 3} more workers`;
            more.setAttribute('aria-expanded', 'false');
            more.addEventListener('click', () => {
                const expanded = more.getAttribute('aria-expanded') === 'true';
                [...list.children].slice(3).forEach(card => { card.hidden = expanded; });
                more.setAttribute('aria-expanded', String(!expanded));
                more.textContent = expanded ? `Show ${workers.length - 3} more workers` : 'Show fewer workers';
            });
            frag.appendChild(more);
        }
        results.replaceChildren(frag);
    }

    function renderWorkerMarkers(workers, fit = true) {
        if (!map || !workerLayer) return;
        if (fit && workers.length) map.fitBounds([
            [Number(latInput?.value || INITIAL_LAT), Number(lngInput?.value || INITIAL_LNG)],
            ...workers.map(w => [w.service_lat, w.service_lng])
        ], { padding: [48, 48], maxZoom: 15 });
        workerLayer.clearLayers();
        workerMarkersById.clear();
        FixItMap.spiderfyItems(workers, 'service_lat', 'service_lng', map).forEach(({ item: w, lat, lng, clustered }) => {
            if (clustered) L.polyline([[w.service_lat, w.service_lng], [lat, lng]], {
                color: '#64748b', weight: 1, interactive: false, className: 'worker-pin-leader'
            }).addTo(workerLayer);
            const marker = L.marker([lat, lng], { icon: FixItMap.workerPhotoIcon(w), title: w.name, alt: w.name });
            const popup = document.createElement('div');
            popup.className = 'worker-map-preview';
            const head = document.createElement('div');
            head.className = 'worker-map-preview-head';
            head.append(FixItMap.workerPortrait(w));
            const identity = document.createElement('div');
            const name = document.createElement('strong'); name.textContent = w.name;
            const verification = document.createElement('span');
            verification.className = 'guided-worker-status' + (w.is_available ? '' : ' is-advance');
            verification.textContent = `Verified · ${workerStatus(w)}`;
            identity.append(name, verification);
            head.append(identity);
            popup.append(head);
            const meta = document.createElement('p');
            meta.textContent = `${workerRating(w)} · ${workerDistance(w)}`;
            popup.append(meta);
            (w.starting_prices || []).forEach(price => {
                const line = document.createElement('p');
                line.textContent = resolveServiceName(price) + ': from ₱' + Number(price.starting_price).toFixed(2) + ' / ' + price.starting_price_unit;
                popup.append(line);
            });
            const actions = document.createElement('div');
            actions.className = 'worker-map-preview-actions';
            if (CUTOVER_ENABLED) {
                const button = document.createElement('button'); button.type = 'button'; button.className = 'btn btn-primary btn-sm';
                button.textContent = 'Select worker'; button.addEventListener('click', () => selectWorkerForBooking(w)); actions.append(button);
            }
            if (WORKER_PROFILE_URL) {
                const profile = document.createElement('a');
                profile.className = 'btn btn-ghost btn-sm';
                profile.href = workerProfileHref(w.id);
                profile.target = '_blank'; profile.rel = 'noopener'; profile.textContent = 'View profile';
                profile.addEventListener('click', event => {
                    event.preventDefault();
                    event.stopPropagation();
                    openWorkerProfile(w);
                });
                actions.append(profile);
            }
            popup.append(actions);
            marker.bindPopup(popup, { closeButton: true, autoPan: true }).addTo(workerLayer);
            let closeTimer;
            const cancelClose = () => { if (closeTimer) clearTimeout(closeTimer); };
            const scheduleClose = () => {
                cancelClose();
                closeTimer = setTimeout(() => {
                    if (active && !popup.matches(':hover') && !popup.contains(document.activeElement)) marker.closePopup();
                }, 220);
            };
            marker.on('mouseover focus', () => { cancelClose(); marker.openPopup(); highlightWorker(w.id, true); });
            marker.on('mouseout blur', scheduleClose);
            popup.addEventListener('mouseenter', cancelClose);
            popup.addEventListener('mouseleave', scheduleClose);
            popup.addEventListener('focusin', cancelClose);
            popup.addEventListener('focusout', scheduleClose);
            marker.on('click', () => {
                highlightWorker(w.id, true);
                const card = results.querySelector('[data-worker-id="' + Number(w.id) + '"]');
                if (card?.hidden) results.querySelector('button[aria-expanded="false"]')?.click();
            });
            if (Number(selectedWorker?.id) === Number(w.id)) marker.getElement()?.classList.add('is-selected');
            workerMarkersById.set(Number(w.id), marker);
        });
    }

    function setComparisonView(view) {
        document.querySelector('.guided-split-grid').dataset.view = view;
        document.querySelectorAll('[data-discovery-view]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.discoveryView === view)));
        if (view === 'map') later(() => map?.invalidateSize(), 0);
    }
    document.querySelectorAll('[data-discovery-view]').forEach(button => button.addEventListener('click', () => setComparisonView(button.dataset.discoveryView), { signal: lifecycle.signal }));

    async function runDiscovery() {
        if (!validateServiceDetails()) return;
        const sequence = ++discoverySequence;
        const ids = selectedServiceIds();
        if (!ids.length) {
            setNotice('Select at least one specific service above.', 'warning');
            if (serviceDrawerBody && !serviceDrawerOpen) setServiceDrawerOpen(true);
            return;
        }
        setNotice('');
        renderState('Finding eligible workers in Bacolod City...');
        const params = new URLSearchParams({
            services: ids.join(','),
            sort: document.getElementById('discoverySortInput')?.value || 'recommended',
        });
        const location = new URLSearchParams({
            lat: latInput?.value || '',
            lng: lngInput?.value || '',
        });
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        const d = mode === 'specific'
            ? (document.getElementById('discoveryDateInput')?.value || '')
            : mode === 'preferred_period' ? (document.getElementById('step2PreferredDate')?.value || '') : '';
        const t = mode === 'specific' ? (document.getElementById('discoverySlotInput')?.value || '') : '';
        params.set('scheduling_mode', mode);
        if (mode === 'multi_day') {
            const parsed = getCurrentCommittedMultiDaySessions();
            if (parsed.error) {
                showSchedulePickerError(parsed.error, parsed.errorControl || document.getElementById('schedulePickerApply'));
                return;
            }
            params.set('sessions', JSON.stringify(parsed.payload));
        }
        if (mode === 'preferred_period') params.set('preferred_period', document.getElementById('step2PreferredPeriod')?.value || 'anytime');
        if (d) params.set('date', d);
        if (t) params.set('slot', t);
        if (preselectedWorkerId > 0) params.set('worker_id', String(preselectedWorkerId));

        try {
            const resp = await fetch(`${form.dataset.api}?${params.toString()}`, {
                method: 'POST', body: location, signal: lifecycle.signal,
                headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            });
            const data = await resp.json().catch(() => ({}));
            if (!active || sequence !== discoverySequence) return;
            if (!resp.ok) {
                renderState(data.error || 'Could not load eligible workers.', 'Retry', runDiscovery);
                return;
            }
            const workers = Array.isArray(data.workers)
                ? data.workers.filter(worker => worker.is_available || worker.accepts_advance_booking)
                : [];
            if (mode === 'multi_day' && workers.length === 0) {
                renderState('No workers can cover every selected shift. Try one of these nearby schedules, or edit your dates and times.', null, null, data.alternatives || []);
                renderWorkerMarkers([]);
                goToStep(2);
                return;
            }
            renderWorkerCards(workers);
            renderWorkerMarkers(workers);
            goToStep(2);
            if (preselectedWorkerId > 0 && workers.length === 1 && Number(workers[0].id) === preselectedWorkerId) {
                selectWorkerForBooking(workers[0], false);
            }
            if (serviceDrawerBody && serviceDrawerOpen && workers.length > 0) setServiceDrawerOpen(false);
        } catch (err) {
            if (!active || sequence !== discoverySequence) return;
            renderState('Network error while checking eligible workers.', 'Retry', runDiscovery);
        }
    }

    function initMap() {
        if (!window.L || map) return;
        // A draggable map consumes vertical swipes on touch screens; tapping still places the pin.
        map = L.map(mapElement, { dragging: !window.matchMedia('(pointer: coarse)').matches, touchZoom: !window.matchMedia('(pointer: coarse)').matches }).setView([INITIAL_LAT, INITIAL_LNG], 13);
        FixItMap.attachTileLayer(map, 'specific-map', noticeBox);
        L.polygon(boundary, { color: '#ea580c', weight: 2, fillOpacity: .025, interactive: false }).addTo(map);
        workerLayer = L.layerGroup().addTo(map);
        map.on('zoomend', () => renderWorkerMarkers(lastWorkers, false));
        customerMarker = L.marker([INITIAL_LAT, INITIAL_LNG], {
            icon: createPinIcon('#0284C7', null),
            title: 'Service destination',
        }).addTo(map);
        if (!HAS_SAVED_PIN) customerMarker.setOpacity(0);
        updateStatusLine(INITIAL_LAT, INITIAL_LNG, HAS_SAVED_PIN ? 'Saved service destination' : 'Bacolod City center');

        map.on('click', ev => {
            const { lat, lng } = ev.latlng;
            if (!isInBacolod(lat, lng)) {
                setNotice('Pin must be inside Bacolod City service boundaries.', 'warning');
                return;
            }
            setNotice('');
            applyDestinationPin(lat.toFixed(6), lng.toFixed(6), true, true);
            window.FixItToast?.success('Location updated', 'Service destination pin updated.');
            goToStep(1);
        });
    }

    function initDestMap() {
        const destEl = document.getElementById('step3DestMap');
        const latField = document.getElementById('step2LatInput');
        const lngField = document.getElementById('step2LngInput');
        if (!window.L || !destEl || !latField || !lngField) return;
        const lat = Number.parseFloat(latField.value) || INITIAL_LAT;
        const lng = Number.parseFloat(lngField.value) || INITIAL_LNG;
        if (!destMap) {
            destMap = L.map(destEl, { dragging: !window.matchMedia('(pointer: coarse)').matches, touchZoom: !window.matchMedia('(pointer: coarse)').matches }).setView([lat, lng], 14);
            L.polygon(boundary, { color: '#ea580c', weight: 2, fillOpacity: .025, interactive: false }).addTo(destMap);
            FixItMap.attachTileLayer(destMap, 'step3DestMap', destEl.parentElement);
            destMarker = L.marker([lat, lng], {
                icon: createPinIcon('#EA580C', null),
                title: 'Service destination',
                draggable: true
            }).addTo(destMap);
            destMarker.on('dragend', () => {
                const pos = destMarker.getLatLng();
                if (!isInBacolod(pos.lat, pos.lng)) {
                    showStep2Error('Service destination pin must stay within Bacolod City boundaries.');
                    const prevLat = Number.parseFloat(latField.value) || lat;
                    const prevLng = Number.parseFloat(lngField.value) || lng;
                    destMarker.setLatLng([prevLat, prevLng]);
                    return;
                }
                applyDestinationPin(pos.lat.toFixed(6), pos.lng.toFixed(6), true, true);
                window.FixItToast?.success('Location updated', 'Service destination pin updated.');
            });
            if (!HAS_SAVED_PIN) destMarker.setOpacity(0);
            destMap.on('click', ev => {
                const { lat: cLat, lng: cLng } = ev.latlng;
                if (!isInBacolod(cLat, cLng)) {
                    showStep2Error('Service destination pin must stay within Bacolod City boundaries.');
                    return;
                }
                const notice = document.getElementById('step2RevalidateNotice');
                if (notice && notice.textContent.includes('Bacolod City boundaries')) {
                    notice.hidden = true;
                    notice.textContent = '';
                }
                applyDestinationPin(cLat.toFixed(6), cLng.toFixed(6), true, true);
                window.FixItToast?.success('Location updated', 'Service destination pin updated.');
            });
            document.getElementById('placeDestinationPin')?.addEventListener('click', () => {
                const center = destMap.getCenter();
                if (!isInBacolod(center.lat, center.lng)) {
                    showStep2Error('Service destination pin must stay within Bacolod City boundaries.');
                    return;
                }
                applyDestinationPin(center.lat.toFixed(6), center.lng.toFixed(6), true, true);
                window.FixItToast?.success('Location updated', 'Service destination pin updated.');
            }, { signal: lifecycle.signal });
            const bindExpandToggle = (btnId, targetEl, mapGetter) => {
                const btn = document.getElementById(btnId);
                if (!btn || !targetEl || btn.dataset.expandBound) return;
                btn.dataset.expandBound = '1';
                btn.addEventListener('click', () => {
                    const expanded = targetEl.classList.toggle('is-map-expanded');
                    btn.setAttribute('aria-expanded', String(expanded));
                    btn.textContent = expanded ? 'Collapse Map' : 'Expand Map';
                    const instance = mapGetter();
                    if (instance) {
                        if (expanded) { instance.dragging?.enable(); instance.touchZoom?.enable(); }
                        else if (window.matchMedia('(pointer: coarse)').matches) { instance.dragging?.disable(); instance.touchZoom?.disable(); }
                        later(() => instance.invalidateSize(), 120);
                    }
                }, { signal: lifecycle.signal });
            };
            bindExpandToggle('btnExpandSpecificMap', mapElement, () => map);
            bindExpandToggle('btnExpandDestMap', destEl, () => destMap);
            const syncManualDestPin = () => {
                const mLat = Number.parseFloat(latField.value);
                const mLng = Number.parseFloat(lngField.value);
                if (!isInBacolod(mLat, mLng)) {
                    showStep2Error('Entered coordinates are outside Bacolod City boundaries.');
                    return;
                }
                destMarker.setLatLng([mLat, mLng]);
                destMap.panTo([mLat, mLng]);
            };
            latField.addEventListener('change', syncManualDestPin);
            lngField.addEventListener('change', syncManualDestPin);
        } else {
            destMap.setView([lat, lng], 14);
            destMarker?.setLatLng([lat, lng]);
        }
    }

    const stage1DateInput = document.getElementById('discoveryDateInput');
    const stage1SlotInput = document.getElementById('discoverySlotInput');
    function syncStage1SlotState() {
        if (!stage1SlotInput) return;
        stage1SlotInput.disabled = false;
        stage1SlotInput.title = '';
    }
    syncStage1SlotState();
    stage1DateInput?.addEventListener('change', () => { syncStage1SlotState(); relockStepsAfterStep1(); });
    stage1SlotInput?.addEventListener('change', relockStepsAfterStep1);

    document.getElementById('clearWorkerFilterLink')?.addEventListener('click', ev => {
        ev.preventDefault();
        clearPreselectedWorkerFilter(true);
    });

    // Event bindings
    toggleDrawerBtn?.addEventListener('click', event => {
        if (!serviceDrawerBody) return;
        setServiceDrawerOpen(!serviceDrawerOpen, event.detail === 0);
    });

    filterInput?.addEventListener('input', () => {
        const q = filterInput.value.trim().toLowerCase();
        form.querySelectorAll('.discovery-category').forEach(cat => {
            let visible = 0;
            cat.querySelectorAll('.discovery-service').forEach(svc => {
                const match = !q || (svc.dataset.serviceName || '').includes(q);
                svc.hidden = !match;
                if (match) visible++;
            });
            cat.hidden = visible === 0;
            if (q && visible > 0) cat.open = true;
        });
    });

    form.querySelectorAll('input[name="services"]').forEach(cb => {
        cb.addEventListener('change', () => {
            updateSelectionSummary();
            renderQuantities();
            if (selectedWorker !== null || lastWorkers.length > 0) {
                relockStepsAfterStep1();
                lastWorkers = [];
                renderState('Service selection changed. Click Find eligible workers to check qualified pros.');
            }
        });
    });

    clearBtn?.addEventListener('click', () => {
        form.querySelectorAll('input[name="services"]:checked').forEach(cb => { cb.checked = false; });
        updateSelectionSummary();
        renderQuantities();
        relockStepsAfterStep1();
        lastWorkers = [];
        renderState('Select one or more services above, optionally set a date/time, and click Find eligible workers.');
    });

    form.addEventListener('submit', ev => {
        ev.preventDefault();
        runDiscovery();
    });
    step1Action?.addEventListener('click', runDiscovery);

    document.getElementById('discoverySortInput')?.addEventListener('change', () => {
        if (selectedServiceIds().length && lastWorkers.length) runDiscovery();
    });

    document.getElementById('stepInd1')?.addEventListener('click', () => goToStep(1));
    document.getElementById('stepInd2')?.addEventListener('click', () => goToStep(2));
    document.getElementById('stepInd3')?.addEventListener('click', () => goToStep(3));
    document.getElementById('btnBackToStep1')?.addEventListener('click', () => goToStep(1));
    document.getElementById('btnBackToStep2')?.addEventListener('click', () => goToStep(2));
    document.getElementById('btnEditServiceDetails')?.addEventListener('click', () => goToStep(1));
    document.querySelectorAll('[data-review-edit]').forEach(button => button.addEventListener('click', () => {
        const target = button.dataset.reviewEdit;
        goToStep(target === 'services' ? 1 : 2);
        later(() => {
            if (target === 'schedule') {
                document.getElementById('schedulePickerTrigger')?.click();
                return;
            }
            const focusTarget = target === 'services'
                ? document.getElementById('toggleServiceDrawerBtn')
                : target === 'worker'
                    ? document.querySelector('.guided-worker-card button')
                    : target === 'destination'
                        ? document.getElementById('step2Street')
                        : document.getElementById('step2Notes');
            focusTarget?.focus?.();
        }, 80);
    }, { signal: lifecycle.signal }));

    document.getElementById('btnAddMultiDaySession')?.addEventListener('click', () => {
        let nextDate = document.querySelector('#guidedMultiDayCalendar .fx-calendar-day:not(:disabled):not([aria-pressed="true"])');
        if (!nextDate && multiDayRows().length < 7) {
            multiDayCalendarMonth = monthFromDateKey(manilaTomorrow());
            renderMultiDayCalendar();
            nextDate = document.querySelector('#guidedMultiDayCalendar .fx-calendar-day:not(:disabled):not([aria-pressed="true"])');
        }
        if (nextDate) nextDate.focus();
        else {
            const status = document.getElementById('guidedMultiDayCalendarStatus');
            if (status) status.textContent = 'Choose a future date on the calendar to add it to the schedule.';
        }
    }, { signal: lifecycle.signal });
    document.querySelectorAll('[data-multiday-preset]').forEach(button => {
        button.addEventListener('click', () => {
            const preset = button.dataset.multidayPreset;
            if (preset === 'reset') {
                multiDayConflicts.clear();
                setMultiDayDates([], 'Dates cleared. Select at least two future work dates.');
                return;
            }
            if (preset === 'back-to-back') {
                const first = dateKeyToUtc(manilaToday());
                first.setUTCDate(first.getUTCDate() + 1);
                const second = new Date(first);
                second.setUTCDate(second.getUTCDate() + 1);
                setMultiDayDates(
                    [dateKeyFromUtc(first), dateKeyFromUtc(second)],
                    'Two consecutive work dates selected. Set each daily shift.',
                );
                window.FixItToast?.info('Schedule preset', 'Schedule preset applied.');
                multiDayCalendarMonth = monthFromDateKey(dateKeyFromUtc(first));
                renderMultiDayCalendar();
                return;
            }
            const dates = [];
            const cursor = dateKeyToUtc(manilaToday());
            while (dates.length < 3) {
                cursor.setUTCDate(cursor.getUTCDate() + 1);
                if ([1, 3, 5].includes(cursor.getUTCDay())) dates.push(dateKeyFromUtc(cursor));
            }
            setMultiDayDates(dates, 'Monday, Wednesday, and Friday dates selected. Set each daily shift.');
            window.FixItToast?.info('Schedule preset', 'Schedule preset applied.');
            multiDayCalendarMonth = monthFromDateKey(dates[0]);
            renderMultiDayCalendar();
        }, { signal: lifecycle.signal });
    });
    document.getElementById('btnCopyMultiDayHours')?.addEventListener('click', () => {
        const rows = multiDayRows();
        if (!rows.length) return;
        const [firstStart, firstEnd] = rows[0].querySelectorAll('select');
        rows.slice(1).forEach(row => {
            const [start, end] = row.querySelectorAll('select');
            start.value = firstStart.value;
            end.value = firstEnd.value;
        });
        refreshMultiDayRows(true);
        window.FixItToast?.info('Hours copied', 'Day 1 shift window copied to all selected dates.');
    }, { signal: lifecycle.signal });
    initializeDatePickers();
    refreshMultiDayRows();

    const schedulePicker = document.getElementById('schedulePickerModal');
    document.getElementById('schedulePickerTrigger')?.addEventListener('click', () => openSchedulePicker());
    document.getElementById('schedulePickerClose')?.addEventListener('click', () => closeSchedulePicker(true));
    document.getElementById('schedulePickerCancel')?.addEventListener('click', () => closeSchedulePicker(true));
    document.getElementById('schedulePickerApply')?.addEventListener('click', applySchedulePicker);
    schedulePicker?.addEventListener('cancel', event => {
        event.preventDefault();
        closeSchedulePicker(true);
    });
    schedulePicker?.addEventListener('click', event => {
        if (event.target === schedulePicker) closeSchedulePicker(true);
    });
    document.querySelectorAll('[data-schedule-picker-mode]').forEach(button => {
        button.addEventListener('click', () => {
            const mode = document.getElementById('step2SchedulingMode');
            if (!mode || mode.value === button.dataset.schedulePickerMode) return;
            mode.value = button.dataset.schedulePickerMode;
            mode.dispatchEvent(new Event('change', { bubbles: true }));
        }, { signal: lifecycle.signal });
    });
    document.getElementById('step2SchedulingMode')?.addEventListener('change', () => {
        const discoveryDate = document.getElementById('discoveryDateInput');
        const discoverySlot = document.getElementById('discoverySlotInput');
        if (discoveryDate) { discoveryDate.value = ''; syncDatePickerTrigger('discoveryDateInput'); }
        if (discoverySlot) discoverySlot.value = '';
        syncSchedulingMode(true);
        relockStepsAfterStep1();
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        if (mode === 'preferred_period' || mode === 'specific' || mode === 'multi_day') openSchedulePicker();
    });
    document.querySelectorAll('input[name="visible_scheduling_mode"]').forEach(radio => radio.addEventListener('change', () => {
        const mode = document.getElementById('step2SchedulingMode');
        if (mode && radio.checked) { mode.value = radio.value; mode.dispatchEvent(new Event('change', { bubbles: true })); }
    }));
    document.getElementById('step2PreferredDate')?.addEventListener('change', () => { resetScheduleSuggestions(); relockStepsAfterStep1(); });
    document.getElementById('step2PreferredPeriod')?.addEventListener('change', () => {
        updateSchedulePickerSummary();
        resetScheduleSuggestions();
        relockStepsAfterStep1();
    });
    ['step2Barangay', 'step2Street', 'step2Landmark'].forEach(id => {
        document.getElementById(id)?.addEventListener('change', relockStepsAfterStep1);
    });
    (() => {
        const photoInput = document.getElementById('step2JobPhoto');
        const errorBox = document.getElementById('step2JobPhotoError');
        const previewBox = document.getElementById('step2JobPhotoPreview');
        const thumbImg = document.getElementById('step2JobPhotoThumb');
        const nameEl = document.getElementById('step2JobPhotoName');
        const sizeEl = document.getElementById('step2JobPhotoSize');
        const removeBtn = document.getElementById('btnRemoveStep2JobPhoto');
        let previewUrl = null;
        const maxBytes = 5 * 1024 * 1024;
        const allowedMime = new Set(['image/jpeg', 'image/png', 'image/webp']);
        const allowedExt = /\.(jpe?g|png|webp)$/i;
        function clearPhoto(keepError = false) {
            if (previewUrl) { URL.revokeObjectURL(previewUrl); previewUrl = null; }
            if (photoInput) photoInput.value = '';
            if (previewBox) previewBox.hidden = true;
            if (!keepError && errorBox) { errorBox.hidden = true; errorBox.textContent = ''; }
        }
        photoInput?.addEventListener('change', () => {
            const file = photoInput.files?.[0];
            if (!file) { clearPhoto(false); return; }
            if (!allowedMime.has(file.type) || !allowedExt.test(file.name || '')) {
                clearPhoto(true);
                if (errorBox) { errorBox.textContent = 'Invalid file. Upload a JPG, PNG, or WebP under 5 MB.'; errorBox.hidden = false; }
                window.FixItToast?.error('Photo not attached', 'Invalid file. Upload a JPG, PNG, or WebP under 5 MB.');
                return;
            }
            if (file.size < 1 || file.size > maxBytes) {
                clearPhoto(true);
                if (errorBox) { errorBox.textContent = 'Invalid file. Upload a JPG, PNG, or WebP under 5 MB.'; errorBox.hidden = false; }
                window.FixItToast?.error('Photo not attached', 'Invalid file. Upload a JPG, PNG, or WebP under 5 MB.');
                return;
            }
            if (errorBox) { errorBox.hidden = true; errorBox.textContent = ''; }
            if (previewUrl) URL.revokeObjectURL(previewUrl);
            previewUrl = URL.createObjectURL(file);
            if (thumbImg) thumbImg.src = previewUrl;
            if (nameEl) nameEl.textContent = file.name;
            if (sizeEl) {
                const kb = file.size / 1024;
                sizeEl.textContent = kb >= 1024 ? (kb / 1024).toFixed(2) + ' MB' : Math.max(1, Math.round(kb)) + ' KB';
            }
            if (previewBox) previewBox.hidden = false;
            window.FixItToast?.success('Photo attached', 'Problem photo attached.');
        });
        removeBtn?.addEventListener('click', () => clearPhoto(false));
    })();
    document.getElementById('btnFindAppointmentSuggestions')?.addEventListener('click', findAppointmentSuggestions);
    const clearSuggestionChoices = () => {
        ++suggestionSequence;
        selectedSuggestionKind = '';
        const list = document.getElementById('step2AppointmentSuggestions');
        if (list) { list.replaceChildren(); list.hidden = true; }
    };
    document.getElementById('step2DatePicker')?.addEventListener('change', () => {
        syncSpecificDiscoveryInputs();
        syncPreferredAt();
        syncRequestedAtFromSelection();
        clearSuggestionChoices();
        revalidateStep2Schedule();
    });
    document.getElementById('step2SlotPicker')?.addEventListener('change', () => {
        syncSpecificDiscoveryInputs();
        syncPreferredAt();
        syncRequestedAtFromSelection();
        updateSchedulePickerSummary();
        clearSuggestionChoices();
        revalidateStep2Schedule();
    });

    document.getElementById('step2RecipientType')?.addEventListener('change', ev => {
        const isOther = ev.target.value === 'adult';
        const wrap = document.getElementById('step2OtherRecipientFields');
        const rName = document.getElementById('step2RecipientName');
        const rPhone = document.getElementById('step2RecipientPhone');
        const rConsent = document.getElementById('step2RecipientConsent');
        if (wrap) wrap.style.display = isOther ? 'grid' : 'none';
        if (rName) rName.required = isOther;
        if (rPhone) rPhone.required = isOther;
        if (rConsent) rConsent.required = isOther;
    });

    function validateServiceDetails() {
        const fail = (message, field) => {
            if (currentStep !== 1) goToStep(1);
            const notice = document.getElementById('step1ValidationError');
            if (notice) { notice.hidden = false; notice.textContent = message; }
            const focusTarget = field?.classList?.contains('fx-calendar-source')
                ? document.getElementById(`${field.id}Trigger`)
                : field;
            focusTarget?.focus?.();
            focusTarget?.reportValidity?.();
            return false;
        };
        const failSchedule = (message, focusTarget = null) => {
            fail(message, null);
            showSchedulePickerError(message, focusTarget);
            return false;
        };
        if (!selectedServiceIds().length) return fail('Choose at least one active specific service.', toggleDrawerBtn);
        for (const quantity of document.querySelectorAll('#step2QuantitiesList input')) {
            if (!quantity.checkValidity()) return fail('Enter a quantity from 1 to 99 for each selected service.', quantity);
        }
        const notes = (document.getElementById('step2Notes')?.value || '').trim();
        const words = notes ? notes.split(/\s+/).length : 0;
        if (words < 5 || notes.length < 20) {
            return fail('Describe the work in at least 5 words and 20 characters.', document.getElementById('step2Notes'));
        }
        const modeField = document.getElementById('step2SchedulingMode');
        const mode = modeField?.value || '';
        if (!mode) return failSchedule('Choose a scheduling preference.', document.querySelector('[data-schedule-picker-mode="specific"]'));
        if (mode === 'specific') {
            if (!document.getElementById('discoveryDateInput')?.value) return failSchedule('Choose your preferred date.', document.getElementById('step2DatePickerTrigger'));
            if (!document.getElementById('discoverySlotInput')?.value) return failSchedule('Choose a 30-minute start time.', document.getElementById('step2SlotPicker'));
        }
        if (mode === 'preferred_period' && !document.getElementById('step2PreferredDate')?.value) {
            return failSchedule('Choose your preferred date for a flexible appointment.', document.getElementById('step2PreferredDateTrigger'));
        }
        if (mode === 'multi_day') {
            const parsed = getCurrentCommittedMultiDaySessions();
            if (parsed.error) {
                return failSchedule(parsed.error, parsed.errorControl || document.getElementById('schedulePickerApply'));
            }
            const sessionsInput = document.getElementById('guidedMultiDaySessionsInput');
            if (sessionsInput) {
                sessionsInput.disabled = false;
                sessionsInput.value = JSON.stringify(parsed.payload);
            }
        }
        const recipientModeField = document.getElementById('step2RecipientType');
        if (!recipientModeField?.value) return fail('Choose who will receive the service.', recipientModeField);
        const reqIds = ['step2Barangay', 'step2Street', 'step2Landmark'];
        for (const id of reqIds) {
            const el = document.getElementById(id);
            if (el && !el.value.trim()) {
                return fail(`Complete the ${el.labels?.[0]?.textContent?.trim() || 'service address'} field.`, el);
            }
        }
        const mLat = Number.parseFloat(document.getElementById('step2LatInput')?.value || '');
        const mLng = Number.parseFloat(document.getElementById('step2LngInput')?.value || '');
        if (!isInBacolod(mLat, mLng)) {
            return fail('Place the service destination pin within Bacolod City.', document.getElementById('step3DestMap'));
        }
        const pinCb = document.getElementById('step2PinConfirmed');
        if (pinCb && !pinCb.checked) {
            return fail('Confirm that the map pin marks the actual service destination.', pinCb);
        }
        const other = document.getElementById('step2RecipientType')?.value === 'adult';
        if (other) {
            for (const id of ['step2RecipientName', 'step2RecipientPhone', 'step2RecipientConsent']) {
                const field = document.getElementById(id);
                if (field && !field.checkValidity()) return fail('Complete the authorized recipient details and consent.', field);
            }
        }
        const notice = document.getElementById('step1ValidationError');
        if (notice) { notice.hidden = true; notice.textContent = ''; }
        if (latInput) latInput.value = String(mLat);
        if (lngInput) lngInput.value = String(mLng);
        customerMarker?.setLatLng([mLat, mLng]);
        return true;
    }
    function validateBookingDetails() {
        if (!validateServiceDetails()) return false;
        if (!selectedWorker || !step2Eligible) {
            const mode = document.getElementById('step2SchedulingMode')?.value || '';
            showStep2Error(
                mode === 'multi_day'
                    ? 'Select an eligible worker and wait for availability to be confirmed across all work dates.'
                    : 'Select an eligible worker and a feasible appointment before reviewing your request.',
                mode === 'multi_day' ? null : document.getElementById('btnFindAppointmentSuggestions'),
            );
            return false;
        }
        const mode = document.getElementById('step2SchedulingMode')?.value || '';
        if (mode === 'multi_day') {
            const parsed = getCurrentCommittedMultiDaySessions();
            if (parsed.error) {
                showSchedulePickerError(parsed.error, parsed.errorControl || document.getElementById('schedulePickerApply'));
                return false;
            }
            const sessionsInput = document.getElementById('guidedMultiDaySessionsInput');
            if (sessionsInput) {
                sessionsInput.disabled = false;
                sessionsInput.value = JSON.stringify(parsed.payload);
            }
            syncPreferredAt();
            return true;
        }
        syncPreferredAt();
        if (!document.getElementById('guidedPreferredAtInput')?.value) {
            showStep2Error('Select a feasible appointment time.', document.getElementById('btnFindAppointmentSuggestions'));
            return false;
        }
        return true;
    }
    document.getElementById('btnContinueToStep3')?.addEventListener('click', () => goToStep(3));
    nextWorkerAction.addEventListener('click', () => goToStep(3));
    submitForm?.addEventListener('submit', async event => {
        event.preventDefault();
        if (currentStep !== 3 || !step2Eligible || !validateBookingDetails()) {
            if (currentStep === 3) goToStep(2);
            return;
        }
        const errBox = document.getElementById('step3SubmitError');
        const btn = document.getElementById('btnSubmitQuotationRequest');
        if (errBox) { errBox.hidden = true; errBox.textContent = ''; }
        if (submitForm.dataset.declarationsComplete === '0') {
            if (errBox) {
                errBox.hidden = false;
                errBox.textContent = 'Finish your customer profile declarations before submitting a request.';
            }
            return;
        }
        if (submitForm.dataset.cancellationPolicyUnavailable === '1') {
            if (errBox) {
                errBox.hidden = false;
                errBox.textContent = 'The cancellation policy could not be verified. Refresh the page before submitting.';
                errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            return;
        }
        const cancellationAgreement = document.getElementById('specificCancellationAgreement');
        if (cancellationAgreement && !cancellationAgreement.checked) {
            if (errBox) {
                errBox.hidden = false;
                errBox.textContent = 'Read and agree to the cancellation policy before requesting a quotation.';
                errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            cancellationAgreement.focus();
            return;
        }
        if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
        try {
            const actionUrl = submitForm.getAttribute('action') || location.href;
            const resp = await fetch(actionUrl, {
                method: 'POST',
                body: new FormData(submitForm),
                headers: { Accept: 'application/json' },
                signal: lifecycle.signal,
            });
            const data = await resp.json().catch(() => ({}));
            if (resp.ok && data.ok && data.redirect) {
                location.assign(data.redirect);
                return;
            }
            if (errBox) {
                errBox.hidden = false;
                errBox.textContent = data.error || 'Could not submit quotation request. Check your details and try again.';
                errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            window.FixItToast?.show({
                type: 'error',
                title: 'Unable to save changes',
                message: 'Unable to save changes. Check your connection and try again.',
                action: { label: 'Retry', onClick: () => submitForm.requestSubmit() },
            });
        } catch (err) {
            if (err?.name === 'AbortError') return;
            if (errBox) {
                errBox.hidden = false;
                errBox.textContent = 'Network error while submitting quotation request. Please check your connection and try again.';
            }
            window.FixItToast?.show({
                type: 'error',
                title: 'Unable to save changes',
                message: 'Unable to save changes. Check your connection and try again.',
                action: { label: 'Retry', onClick: () => submitForm.requestSubmit() },
            });
        } finally {
            if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); }
        }
    });

    function updateLiveQuoteEstimator() {
        const summaryEl = document.getElementById('liveQuoteSummary');
        const rangeEl = document.getElementById('liveQuoteRange');
        const metaEl = document.getElementById('liveQuoteMeta');
        const noticeEl = document.getElementById('liveQuoteNotice');
        if (!summaryEl || !rangeEl) return;

        const checked = Array.from(document.querySelectorAll('input[name="services"]:checked'));
        if (!checked.length) {
            summaryEl.textContent = 'Select one or more services to see the approved fixed/itemized labor range.';
            rangeEl.textContent = '—';
            if (metaEl) metaEl.textContent = 'Approved labor floor–ceiling';
            if (noticeEl) noticeEl.textContent = 'Fixed/itemized quotation only — final labor & materials are reviewed before you accept. Qualified workers only.';
            return;
        }

        let minTotal = 0;
        let maxTotal = 0;
        let hasPendingRef = false;
        const names = [];

        checked.forEach(cb => {
            const labelSpan = cb.closest('label')?.querySelector('span');
            if (labelSpan) names.push(labelSpan.textContent.trim());
            const qtyInput = document.querySelector(`input[name="quantities[${cb.value}]"]`);
            const qty = Math.max(1, Number.parseInt(qtyInput?.value || '1', 10) || 1);
            const refStatus = cb.dataset.referenceStatus || '';
            const lo = Number.parseFloat(cb.dataset.priceLower || '0') || 0;
            const hi = Number.parseFloat(cb.dataset.priceUpper || '0') || 0;
            if (refStatus === 'pending_reference' || (lo <= 0 && hi <= 0)) {
                hasPendingRef = true;
            } else {
                minTotal += lo * qty;
                maxTotal += hi * qty;
            }
        });

        const dateVal = document.getElementById('step2PreferredDate')?.value || document.getElementById('step2SpecificDate')?.value || '';
        const selectedWorkerName = document.querySelector('#step2WorkerBanner strong')?.textContent?.trim() || '';
        const parts = [`${checked.length} ${checked.length === 1 ? 'service' : 'services'}: ${names.slice(0, 2).join(', ')}${names.length > 2 ? ` +${names.length - 2} more` : ''}`];
        if (selectedWorkerName) parts.push(`Worker: ${selectedWorkerName}`);
        if (dateVal) parts.push(`Date: ${dateVal}`);
        summaryEl.textContent = parts.join(' · ');

        const fmt = (n) => '₱' + Math.round(n).toLocaleString('en-PH');
        if (minTotal > 0 || maxTotal > 0) {
            rangeEl.textContent = hasPendingRef
                ? `${fmt(minTotal)} – ${fmt(maxTotal)} + pending`
                : `${fmt(minTotal)} – ${fmt(maxTotal)}`;
        } else {
            rangeEl.textContent = 'Worker quotation required';
        }
        if (metaEl) metaEl.textContent = hasPendingRef ? 'Includes service pending reference range' : 'Approved fixed/itemized labor floor–ceiling';
        if (noticeEl) noticeEl.textContent = 'Labor stays within the approved range; materials are itemized separately before you accept. Qualified workers only.';
    }

    document.addEventListener('change', (ev) => {
        if (ev.target?.matches?.('input[name="services"], input[name^="quantities["], #step2PreferredDate, #step2SpecificDate, #guidedWorkerId')) {
            updateLiveQuoteEstimator();
        }
    }, { signal: lifecycle.signal });
    document.addEventListener('input', (ev) => {
        if (ev.target?.matches?.('input[name^="quantities["]')) updateLiveQuoteEstimator();
    }, { signal: lifecycle.signal });
    document.getElementById('discoveryClearBtn')?.addEventListener('click', () => later(updateLiveQuoteEstimator, 20), { signal: lifecycle.signal });
    document.getElementById('specific-results')?.addEventListener('click', () => later(updateLiveQuoteEstimator, 60), { signal: lifecycle.signal });

    initMap();
    initDestMap();
    const mapResize = new ResizeObserver(() => { if (mapElement.getClientRects().length) map?.invalidateSize(); });
    mapResize.observe(mapElement);
    if (!window.L) setNotice('The map could not load. You can still compare workers using your saved location.', 'warning');
    updateSelectionSummary();
    renderQuantities();
    syncSchedulingMode();
    updateLiveQuoteEstimator();
    return () => {
        active = false;
        lifecycle.abort();
        mapResize.disconnect();
        timers.forEach(clearTimeout);
        window.FixItDisclosureMotion.cancelPanel(serviceDrawerShell);
        map?.remove();
        destMap?.remove();
    };
};
