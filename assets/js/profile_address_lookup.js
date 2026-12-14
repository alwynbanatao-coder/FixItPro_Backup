(function () {
    'use strict';

    const houseKeys = ['house_number', 'house_name', 'unit', 'flat', 'block', 'lot'];
    const streetKeys = ['road', 'pedestrian', 'street', 'footway', 'path', 'residential', 'subdivision', 'purok', 'sitio'];
    const barangayKeys = ['suburb', 'neighbourhood', 'quarter', 'hamlet', 'locality', 'village', 'city_district'];

    function valueFrom(address, keys) {
        return keys.map(key => address[key]).filter(value => typeof value === 'string' && value.trim() !== '');
    }

    function normalizeBarangay(value) {
        return String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/^\s*(barangay|brgy\.?)\s*/i, '')
            .toLowerCase()
            .replace(/[^a-z0-9]/g, '');
    }

    function matchBarangay(select, candidates) {
        if (!select) return null;
        const normalized = new Set(candidates.map(normalizeBarangay).filter(Boolean));
        if (!normalized.size) return null;
        const matches = Array.from(select.options).filter(option =>
            option.value && normalized.has(normalizeBarangay(option.value))
        );
        return matches.length === 1 ? matches[0] : null;
    }

    function create(options) {
        const { endpoint, csrfToken, houseInput, streetInput, barangaySelect, status, debounceMs = 500, replaceOnLookup = false } = options;
        const touched = new Set();
        const lastAutoValue = new Map();
        let timer = null;
        let controller = null;
        let sequence = 0;
        let destroyed = false;

        function setStatus(state, message) {
            if (!status) return;
            status.dataset.state = state;
            status.setAttribute('aria-busy', state === 'loading' ? 'true' : 'false');
            status.textContent = message;
        }

        function protectManualEdit(field) {
            if (!field) return;
            const markTouched = () => touched.add(field);
            field.addEventListener('input', markTouched);
            field.addEventListener('change', markTouched);
        }

        [houseInput, streetInput, barangaySelect].forEach(protectManualEdit);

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

        function canFill(field) {
            if (replaceOnLookup) return Boolean(field);
            if (!field || touched.has(field)) return false;
            const currentValue = String(field.value || '').trim();
            return currentValue === '' || currentValue === lastAutoValue.get(field);
        }

        function fill(field, value) {
            const cleanValue = Array.from(new Set(value.map(part => part.trim()).filter(Boolean))).join(', ');
            if (replaceOnLookup && field) {
                field.value = cleanValue;
                lastAutoValue.set(field, cleanValue);
                return Boolean(cleanValue);
            }
            if (!cleanValue || !canFill(field)) return false;
            field.value = cleanValue;
            lastAutoValue.set(field, cleanValue);
            return true;
        }

        async function request(lat, lng, requestId) {
            controller = new AbortController();
            try {
                const response = await fetch(endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                        'X-CSRF-Token': csrfToken,
                    },
                    body: new URLSearchParams({ lat: String(lat), lng: String(lng) }),
                    signal: controller.signal,
                });
                const payload = await response.json();
                if (requestId !== sequence || destroyed) return;
                if (!response.ok || !payload.success) {
                    throw new Error(payload.message || 'Address details could not be retrieved. Enter them manually.');
                }
                if (payload.city !== 'Bacolod City' || payload.city_verified !== true) {
                    throw new Error('The selected pin could not be confirmed as inside Bacolod City. Check it and enter the address manually.');
                }

                const address = payload.address && typeof payload.address === 'object' ? payload.address : {};
                const houseFilled = fill(houseInput, valueFrom(address, houseKeys));
                const streetFilled = fill(streetInput, valueFrom(address, streetKeys));
                const barangay = matchBarangay(barangaySelect, valueFrom(address, barangayKeys));
                const barangayFilled = Boolean(barangay && barangaySelect && (replaceOnLookup || !touched.has(barangaySelect)));
                if (replaceOnLookup && barangaySelect && !barangay) {
                    barangaySelect.value = '';
                    lastAutoValue.set(barangaySelect, '');
                }
                if (barangayFilled) {
                    barangaySelect.value = barangay.value;
                    lastAutoValue.set(barangaySelect, barangay.value);
                }

                if (houseFilled || streetFilled || barangayFilled) {
                    setStatus('success', 'Address details were suggested from the pin. Review or correct them, then confirm the address.');
                } else {
                    setStatus('success', 'Pin checked inside Bacolod City. No new address details were available; enter them manually and confirm.');
                }
            } catch (error) {
                if (error.name === 'AbortError' || requestId !== sequence || destroyed) return;
                setStatus('error', error.message || 'Address lookup failed. Check the pin and enter the address manually.');
            } finally {
                if (requestId === sequence) controller = null;
            }
        }

        function lookup(lat, lng) {
            cancel();
            const requestId = sequence;
            if (!Number.isFinite(Number(lat)) || !Number.isFinite(Number(lng))) {
                setStatus('error', 'Choose a valid map pin before looking up address details.');
                return;
            }
            setStatus('loading', 'Checking the Bacolod pin and privately looking up available address details…');
            timer = setTimeout(() => {
                timer = null;
                request(Number(lat), Number(lng), requestId);
            }, debounceMs);
        }

        function destroy() {
            destroyed = true;
            cancel();
        }

        return { lookup, cancel, destroy };
    }

    window.FixItProfileAddressLookup = { create };
})();
