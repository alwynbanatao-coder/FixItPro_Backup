(function () {
    'use strict';

    const DEFAULT_DEBOUNCE_MS = 350;
    const FETCH_TIMEOUT_MS = 4500;
    const STREET_KEYS = ['road', 'pedestrian', 'street', 'residential', 'footway', 'path', 'subdivision', 'purok', 'sitio'];
    const BARANGAY_KEYS = ['suburb', 'quarter', 'neighbourhood', 'village', 'hamlet', 'locality', 'city_district'];
    const LANDMARK_KEYS = ['amenity', 'building', 'shop', 'leisure', 'tourism', 'office', 'craft', 'subdivision', 'neighbourhood'];

    function cleanPart(value) {
        return typeof value === 'string' ? value.trim() : '';
    }

    function normalizeBarangay(value) {
        return String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/\b(poblacion|bacolod|city|negros\s+occidental)\b/gi, '')
            .replace(/^\s*(barangay|brgy\.?)\s*/i, '')
            .toLowerCase()
            .replace(/[^a-z0-9]/g, '');
    }

    function matchBarangayOption(select, candidates) {
        if (!select) return null;
        const normalizedCandidates = candidates.map(normalizeBarangay).filter(Boolean);
        if (!normalizedCandidates.length) return null;
        const options = Array.from(select.options || []).filter(opt => opt.value);
        for (const candidate of normalizedCandidates) {
            const exact = options.filter(opt => normalizeBarangay(opt.value) === candidate);
            if (exact.length === 1) return exact[0].value;
        }
        for (const candidate of normalizedCandidates) {
            if (candidate.length < 4) continue;
            const partial = options.filter(opt => {
                const normOpt = normalizeBarangay(opt.value);
                return normOpt.length >= 4 && (normOpt.includes(candidate) || candidate.includes(normOpt));
            });
            if (partial.length === 1) return partial[0].value;
        }
        return null;
    }

    function haversineKm(lat1, lng1, lat2, lng2) {
        const dLat = (lat2 - lat1) * Math.PI / 180;
        const dLng = (lng2 - lng1) * Math.PI / 180;
        const a = Math.sin(dLat / 2) ** 2
            + Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) * Math.sin(dLng / 2) ** 2;
        return 6371 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(Math.max(0, 1 - a)));
    }

    function nearestBarangay(lat, lng, select, barangayCoordinates) {
        if (!Number.isFinite(lat) || !Number.isFinite(lng)) return null;
        let bestName = null;
        let bestDist = Infinity;

        if (barangayCoordinates && typeof barangayCoordinates === 'object') {
            for (const [name, coords] of Object.entries(barangayCoordinates)) {
                if (!Array.isArray(coords) || coords.length !== 2) continue;
                const bLat = Number(coords[0]);
                const bLng = Number(coords[1]);
                if (!Number.isFinite(bLat) || !Number.isFinite(bLng)) continue;
                const dist = haversineKm(lat, lng, bLat, bLng);
                if (dist < bestDist) {
                    bestDist = dist;
                    bestName = name;
                }
            }
        }

        if (!bestName && select) {
            for (const opt of Array.from(select.options || [])) {
                const bLat = Number(opt.dataset?.lat);
                const bLng = Number(opt.dataset?.lng);
                if (!opt.value || !Number.isFinite(bLat) || !Number.isFinite(bLng)) continue;
                const dist = haversineKm(lat, lng, bLat, bLng);
                if (dist < bestDist) {
                    bestDist = dist;
                    bestName = opt.value;
                }
            }
        }

        return bestName;
    }

    function extractAddressParts(payload, lat, lng, barangaySelect, barangayCoordinates) {
        const address = payload && typeof payload.address === 'object' ? payload.address : {};
        const houseNo = cleanPart(address.house_number || address.house_name || '');
        let road = '';
        for (const key of STREET_KEYS) {
            const v = cleanPart(address[key]);
            if (v) {
                road = v;
                break;
            }
        }
        const street = [houseNo, road].filter(Boolean).join(' ').trim();

        const brgyCandidates = BARANGAY_KEYS.map(k => cleanPart(address[k])).filter(Boolean);
        let barangay = matchBarangayOption(barangaySelect, brgyCandidates);
        if (!barangay) {
            const displayTokens = cleanPart(payload?.display_name || '')
                .split(',')
                .map(cleanPart)
                .filter(Boolean);
            barangay = matchBarangayOption(barangaySelect, displayTokens);
        }
        let usedNearestFallback = false;
        if (!barangay) {
            barangay = nearestBarangay(lat, lng, barangaySelect, barangayCoordinates);
            usedNearestFallback = Boolean(barangay);
        }

        let landmark = cleanPart(payload?.name || '');
        const normLandmark = normalizeBarangay(landmark);
        const normStreet = normalizeBarangay(street);
        const normBrgy = normalizeBarangay(barangay || '');
        if (!landmark || normLandmark === 'bacolod' || normLandmark === normStreet || (normBrgy && normLandmark === normBrgy)) {
            landmark = '';
            for (const key of LANDMARK_KEYS) {
                const candidate = cleanPart(address[key]);
                const normCandidate = normalizeBarangay(candidate);
                if (candidate && normCandidate !== normStreet && (!normBrgy || normCandidate !== normBrgy)) {
                    landmark = candidate;
                    break;
                }
            }
        }
        if (!landmark) {
            if (street) landmark = 'Near ' + street;
            else if (barangay) landmark = 'Near ' + barangay;
        }

        return {
            barangay: barangay || '',
            street,
            landmark,
            source: usedNearestFallback ? 'nominatim_nearest_barangay' : 'nominatim'
        };
    }

    function syncComboboxDisplay(select) {
        if (!select) return;
        const selectedOption = select.options && select.selectedIndex >= 0 ? select.options[select.selectedIndex] : (select.options ? select.options[0] : null);

        const combobox = select.closest('.fx-combobox');
        if (combobox) {
            const trigger = combobox.querySelector('.fx-combobox-trigger');
            const triggerLabel = combobox.querySelector('.fx-combobox-trigger-label');
            if (triggerLabel) {
                triggerLabel.textContent = selectedOption ? selectedOption.textContent.trim() : 'Select an option';
            }
            if (trigger) {
                trigger.classList.toggle('is-placeholder', !select.value);
            }
        }

        const wrap = select.closest('.fx-combo-wrap');
        const input = wrap ? wrap.querySelector('.fx-combo-input') : null;
        if (input) {
            input.value = selectedOption && selectedOption.value ? selectedOption.textContent.trim() : '';
        }

        if (select.id === 'step2Barangay' || select.name === 'barangay') {
            const locChip = typeof document !== 'undefined' ? document.querySelector('#fxSummaryLocationChip span') : null;
            if (locChip) {
                const brgyVal = select.value ? select.value.trim() : '';
                locChip.textContent = brgyVal ? `${brgyVal}, Bacolod` : 'Bacolod City';
            }
        }
    }

    function setSelectSilently(select, value) {
        if (!select || !value) return false;
        const options = Array.from(select.options || []);
        let opt = options.find(o => o.value === value);
        if (!opt) {
            const normTarget = normalizeBarangay(value);
            if (normTarget) {
                opt = options.find(o => o.value && normalizeBarangay(o.value) === normTarget);
            }
        }
        if (!opt) return false;
        select.value = opt.value;
        syncComboboxDisplay(select);
        return true;
    }

    function create(config = {}) {
        const {
            barangaySelect = null,
            streetInput = null,
            landmarkInput = null,
            barangayCoordinates = null,
            statusEl = null,
            endpoint = '/api/reverse_geocode.php',
            csrfToken = '',
            debounceMs = DEFAULT_DEBOUNCE_MS,
            onFilled = null
        } = config;

        let timer = null;
        let controller = null;
        let sequence = 0;

        function setStatus(state, text) {
            if (!statusEl) return;
            if ('state' in (statusEl.dataset || {})) statusEl.dataset.state = state;
            else if (statusEl.dataset) statusEl.dataset.state = state;
            statusEl.textContent = text;
        }

        function cancel() {
            sequence++;
            if (timer !== null) {
                clearTimeout(timer);
                timer = null;
            }
            if (controller) {
                controller.abort();
                controller = null;
            }
        }

        async function runLookup(lat, lng, requestId) {
            controller = new AbortController();
            const timeout = setTimeout(() => controller?.abort(), FETCH_TIMEOUT_MS);
            try {
                const res = await fetch(endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                        'X-CSRF-Token': csrfToken
                    },
                    body: new URLSearchParams({ lat: String(lat), lng: String(lng) }),
                    signal: controller.signal
                });
                const payload = await res.json();
                if (requestId !== sequence) return;
                if (!res.ok || !payload.success) {
                    throw new Error(payload.message || 'Address lookup is unavailable. Please enter the address manually.');
                }
                if (payload.city !== 'Bacolod City' || payload.city_verified !== true) {
                    throw new Error('The returned address could not be verified inside Bacolod City. Please review the pin.');
                }

                const parts = extractAddressParts(payload, lat, lng, barangaySelect, barangayCoordinates);
                const brgyApplied = setSelectSilently(barangaySelect, parts.barangay);
                if (streetInput && parts.street) streetInput.value = parts.street;

                const filledSummary = [parts.street, parts.barangay].filter(Boolean).join(', ');
                if (parts.street || brgyApplied) {
                    setStatus(
                        'success',
                        filledSummary
                            ? `Address filled from map pin (${filledSummary}) — review or edit if needed.`
                            : 'Address filled from map pin — review or edit if needed.'
                    );
                } else {
                    setStatus('idle', 'Pin placed inside Bacolod City. Please enter the street manually.');
                }
                onFilled?.(parts);
            } catch (error) {
                if (requestId !== sequence) return;
                const fallbackBrgy = nearestBarangay(lat, lng, barangaySelect, barangayCoordinates);
                const brgyApplied = setSelectSilently(barangaySelect, fallbackBrgy);
                if (brgyApplied) {
                    setStatus('idle', `Address lookup unavailable. Barangay suggested as ${fallbackBrgy}; enter the street manually.`);
                } else {
                    setStatus('idle', 'Map pin saved. Automatic address lookup is unavailable right now; please fill the address fields.');
                }
                onFilled?.({
                    barangay: fallbackBrgy || '',
                    street: '',
                    source: 'offline_fallback'
                });
            } finally {
                clearTimeout(timeout);
                if (controller && requestId === sequence) controller = null;
            }
        }

        function lookup(lat, lng) {
            cancel();
            const nLat = Number(lat);
            const nLng = Number(lng);
            if (!Number.isFinite(nLat) || !Number.isFinite(nLng)) return;
            const requestId = ++sequence;
            setStatus('loading', 'Looking up address for this map pin…');
            timer = setTimeout(() => {
                timer = null;
                runLookup(nLat, nLng, requestId);
            }, debounceMs);
        }

        return { lookup, cancel, _extractAddressParts: extractAddressParts, _nearestBarangay: nearestBarangay };
    }

    window.FixItPinAutofill = {
        create,
        syncSelectDisplay: syncComboboxDisplay,
        _extractAddressParts: extractAddressParts,
        _nearestBarangay: nearestBarangay
    };
})();
