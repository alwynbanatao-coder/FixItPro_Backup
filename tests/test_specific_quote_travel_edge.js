// Real Microsoft Edge + CDP verification against one isolated synthetic booking.
const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const { spawn, spawnSync } = require('child_process');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const os = require('os');

const root = path.resolve(__dirname, '..');
const php = 'C:/xampp/php/php.exe';
const base = 'http://127.0.0.1:8097/Skilledworkers2-backup-20261122';
const journeyMode = process.argv[2] === 'journey';
const arrivalMode = process.argv[2] === 'arrival' || journeyMode;
const output = path.join(__dirname, 'output', journeyMode ? 'phase6-journey' : (arrivalMode ? 'phase4b' : 'phase4a'));
const env = { ...process.env, DB_NAME: 'skilledworker_backupdb_test', DB_PORT: '3307', BASE_URL: '/Skilledworkers2-backup-20261122', FIXITPRO_PHASE3B_TEST: '1', PHASE4A_BROWSER_TOKEN: crypto.randomBytes(24).toString('hex') };
const passed = [];

function fixtureCommand(mode, data) {
  const result = spawnSync(php, ['tests/test_specific_quote_travel_phase4a.php', mode], {
    cwd: root, env, input: data ? JSON.stringify(data) : undefined, encoding: 'utf8', maxBuffer: 1024 * 1024,
    windowsHide: true,
  });
  if (result.status !== 0) throw new Error(`${mode} failed: ${result.stderr || result.stdout}`);
  return result.stdout;
}
async function ready() {
  for (let i = 0; i < 60; i++) {
    try {
      const response = await fetch(`${base}/__phase4a/health`);
      if (response.ok && await response.text() === 'PHASE4A_BROWSER_TEST') return;
    } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  throw new Error('Isolated PHP browser server did not start.');
}
function check(value, label) {
  if (!value) throw new Error(`FAIL: ${label}`);
  passed.push(label);
  console.log(`PASS: ${label}`);
}

(async () => {
  let fixture, server, browser;
  let serverError = '';
  let sessionDir;
  let browserProduct = '';
  const sessionIds = [];
  let failed = null;
  try {
    fixture = JSON.parse(fixtureCommand(journeyMode ? 'browser_lifecycle_setup' : 'browser_setup'));
    fs.mkdirSync(output, { recursive: true });
    sessionDir = fs.mkdtempSync(path.join(os.tmpdir(), 'fixitpro-phase4a-sessions-'));
    server = spawn(php, ['-d', `session.save_path=${sessionDir}`, '-S', '127.0.0.1:8097', '-t', root, 'tests/phase4a_browser_router.php'], {
      cwd: root, env, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'],
    });
    server.stderr.on('data', data => { serverError += String(data).slice(-2000); });
    await ready();
    browser = await chromium.launch({ channel: 'msedge', headless: true });
    const worker = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    const customer = await browser.newContext({ viewport: { width: 375, height: 812 } });
    const outsider = await browser.newContext();
    const admin = await browser.newContext();
    const wp = await worker.newPage();
    const cp = await customer.newPage();
    const op = await outsider.newPage();
    const ap = await admin.newPage();
    const cdp = await worker.newCDPSession(wp);
    const version = await cdp.send('Browser.getVersion');
    browserProduct = version.product;
    check(/Edg/i.test(version.product), `Microsoft Edge CDP connected (${version.product})`);
    await worker.grantPermissions(['geolocation']);
    await cdp.send('Emulation.setGeolocationOverride', { latitude: 10.6765, longitude: 122.9509, accuracy: 10 });

    const login = async (page, id) => {
      const url = `${base}/__phase4a/auth?id=${id}&token=${env.PHASE4A_BROWSER_TOKEN}`;
      const probe = await page.request.get(url, { maxRedirects: 0 });
      check(probe.status() === 302, `Isolated browser auth responds with redirect (${probe.status()})`);
      const destination = new URL(probe.headers().location, base).toString();
      const destinationProbe = await page.request.get(destination, { maxRedirects: 0 });
      check(destinationProbe.status() === 200, `Authenticated landing page responds (${destinationProbe.status()}, location=${destinationProbe.headers().location || ''})`);
      await page.goto(destination);
      check(!page.url().includes('/login.php'), 'Synthetic participant authenticated in isolated browser');
    };
    await login(wp, fixture.fx.worker);
    await login(cp, fixture.fx.customer);
    const roleGate = {
      worker: await (await worker.request.get(`${base}/__phase4a/diagnostic?token=${env.PHASE4A_BROWSER_TOKEN}`)).json(),
      customer: await (await customer.request.get(`${base}/__phase4a/diagnostic?token=${env.PHASE4A_BROWSER_TOKEN}`)).json()
    };
    check(roleGate.worker.quote_enabled && roleGate.worker.travel_enabled && roleGate.worker.session_in_temp
      && roleGate.customer.quote_enabled && roleGate.customer.travel_enabled && roleGate.customer.session_in_temp,
      'Isolated browser feature gate uses temporary sessions on the test database');
    await login(op, fixture.fx.otherCustomer);
    await login(ap, fixture.fx.admin);
    if (journeyMode) {
      await wp.goto(`${base}/worker/profile.php`);
      const accountText = await wp.locator('main').innerText();
      const servicePricingLink = wp.getByRole('link', { name: 'Services & pricing', exact: true });
      check(!accountText.includes('Apply for Services') && !accountText.includes('My Applications')
        && await servicePricingLink.count() === 1
        && (await servicePricingLink.getAttribute('href')).includes('/worker/profile.php?specific_services=1'),
        'Account omits duplicate service applications while Services & pricing remains in navigation');
      const serviceIds = [fixture.fx.application_service, fixture.fx.application_service_2];
      const credentialId = fixture.fx.certs[0];
      await wp.goto(`${base}/worker/profile.php?specific_services=1&apply=1`);
      await wp.locator('#openServiceBuilder').click();
      const electricalId = await wp.locator('#builderServiceList .builder-svc-check[data-name*="Electrical"]').first().getAttribute('data-sid');
      const plumbingId = await wp.locator('#builderServiceList .builder-svc-check[data-name*="Plumbing"]').first().getAttribute('data-sid');
      const requirementText = await wp.evaluate(ids => ids.map(id => document.getElementById(`builderEvidenceTemplate-${id}`).content.textContent), [electricalId, plumbingId]);
      check(requirementText[0].includes('EIM') && !requirementText[0].includes('Plumbing NC II')
        && requirementText[1].includes('Plumbing NC II') && !requirementText[1].includes('EIM NC II'),
        'Electrical and Plumbing application guidance stays scoped to its own trade');
      let expectedStartingPrice = 0;
      for (const [index, serviceId] of serviceIds.entries()) {
        const serviceCheck = wp.locator(`#builderServiceList .builder-svc-check[value="${serviceId}"]`);
        await serviceCheck.check();
        const evidencePanel = wp.locator(`#builderEvidencePanel-${serviceId}`);
        await evidencePanel.locator(`input[name="credentials[${serviceId}][]"][value="${credentialId}"]`).check();
        const minimumPrice = await serviceCheck.getAttribute('data-min') || '650';
        if (index === 0) expectedStartingPrice = Number(minimumPrice);
        await wp.locator(`#builderPricingBody input[name="starting_prices[${serviceId}]"]`).fill(minimumPrice);
        await evidencePanel.locator(`textarea[name="evidence_summaries[${serviceId}]"]`)
          .fill(`Synthetic practical evidence summary for service ${index + 1}.`);
      }
      const captureDir = process.env.FIXITPRO_VISUAL_CAPTURE_DIR;
      const visualDir = captureDir ? path.resolve(captureDir) : fs.mkdtempSync(path.join(os.tmpdir(), 'fixitpro-service-evidence-'));
      if (captureDir) fs.mkdirSync(visualDir, { recursive: true });
      const visualFiles = [];
      try {
        for (const theme of ['light', 'dark']) {
          await wp.evaluate(value => {
            document.documentElement.setAttribute('data-theme', value);
            localStorage.setItem('sw-theme', value);
          }, theme);
          for (const viewport of [{ width: 1280, height: 900, label: 'desktop' }, { width: 375, height: 812, label: 'mobile' }]) {
            await wp.setViewportSize({ width: viewport.width, height: viewport.height });
            const hasHorizontalOverflow = await wp.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
            check(!hasHorizontalOverflow, `Worker service builder fits ${viewport.label} at ${theme} theme`);
            const imagePath = path.join(visualDir, `${theme}-${viewport.label}.png`);
            visualFiles.push(imagePath);
            await wp.screenshot({ path: imagePath, fullPage: true });
          }
        }
      } finally {
        if (!captureDir) {
          visualFiles.forEach(imagePath => { if (fs.existsSync(imagePath)) fs.unlinkSync(imagePath); });
          fs.rmdirSync(visualDir);
        }
      }
      await wp.evaluate(() => {
        document.documentElement.setAttribute('data-theme', 'light');
        localStorage.setItem('sw-theme', 'light');
      });
      await wp.setViewportSize({ width: 1280, height: 900 });
      const serviceId = fixture.fx.application_service;
      await wp.locator('#btnBatchSubmit').click();
      await wp.waitForLoadState('domcontentloaded');
      check(await wp.locator('.alert-success[role="status"]').innerText().then(text => text.includes('submitted for review')),
        'Worker submits the service application and starting price through the visible application form');
      await ap.goto(`${base}/admin/verifications.php?specific_services=1`);
      const reviewForm = ap.locator(`form:has(input[name="service_id"][value="${serviceId}"])`);
      await reviewForm.waitFor();
      await reviewForm.locator(`textarea[name="relevance[${credentialId}]"]`)
        .fill('The retained verified practical evidence documents relevant work for this service.');
      await reviewForm.locator('textarea[name="reason"]').fill('Synthetic browser verification: evidence reviewed and relevant.');
      await reviewForm.locator('select[name="decision"]').selectOption('approved');
      await reviewForm.getByRole('button', { name: 'Record service decision' }).click();
      await ap.waitForLoadState('domcontentloaded');
      check(await ap.locator('.alert-success[role="status"]').innerText().then(text => text.includes('Service changes saved')),
        'Administrator approves the individual service application through the review form');
      await wp.goto(`${base}/worker/profile.php?specific_services=1&service=${serviceId}#service-${serviceId}`);
      const serviceDetails = wp.locator(`#service-${serviceId}`);
      check((await serviceDetails.locator('summary').innerText()).includes('Approved (Inactive)'),
        'Worker sees administrator approval before activation');
      await serviceDetails.locator(`form:has(input[name="service_action"][value="activation"])`)
        .getByRole('button', { name: 'Activate Service' }).click();
      await wp.waitForLoadState('domcontentloaded');
      await wp.goto(`${base}/worker/profile.php?specific_services=1&service=${serviceId}#service-${serviceId}`);
      check((await wp.locator(`#service-${serviceId} summary`).innerText()).includes('Active & Eligible'),
        'Worker activates the approved service and sees it bookable');

      await cp.goto(`${base}/customer/discover.php`);
      const requestedService = cp.locator(`input[name="services"][value="${serviceId}"]`);
      const serviceDrawerToggle = cp.locator('#toggleServiceDrawerBtn');
      if (await serviceDrawerToggle.getAttribute('aria-expanded') !== 'true') await serviceDrawerToggle.click();
      await requestedService.evaluate(input => { input.closest('details').open = true; });
      await requestedService.locator('xpath=..').click();
      check(await requestedService.isChecked(), 'Customer selects the newly approved service from the catalog');
      await cp.locator('#step2RecipientType').selectOption('self');
      await cp.locator('#step2Barangay').selectOption('Barangay 1');
      await cp.locator('#step2Street').fill('Synthetic Lacson Street');
      await cp.locator('#step2Landmark').fill('Near synthetic landmark');
      await cp.locator('#placeDestinationPin').click();
      await cp.locator('#step2PinConfirmed').check();
      await cp.locator('#step2Notes').fill('Synthetic customer request for the newly approved service.');
      await cp.locator('input[name="visible_scheduling_mode"][value="specific"]').check();
      const requestDate = new Date(Date.now() + 4 * 86400000).toISOString().slice(0, 10);
      await cp.locator('#discoveryDateInput').fill(requestDate);
      await cp.locator('#discoverySlotInput').selectOption('10:00');
      const discoveryResponsePromise = cp.waitForResponse(response => response.url().includes('/api/dss.php'));
      await cp.locator('#btnFindWorkers').click();
      const discoveryResponse = await discoveryResponsePromise;
      const discoveryData = await discoveryResponse.json();
      check(discoveryResponse.ok() && Array.isArray(discoveryData.workers),
        `Customer DSS request succeeds (${discoveryResponse.status()}${discoveryData.error ? `: ${discoveryData.error}` : ''})`);
      check(discoveryData.workers.some(worker => Number(worker.id) === Number(fixture.fx.worker)),
        `DSS includes the newly approved worker (eligible IDs: ${(discoveryData.workers || []).map(worker => worker.id).join(', ') || 'none'})`);
      const workerCard = cp.locator(`.guided-worker-card[data-worker-id="${fixture.fx.worker}"]`);
      await workerCard.waitFor({ state: 'visible', timeout: 5000 });
      check((await workerCard.innerText()).includes(expectedStartingPrice.toFixed(2)),
        'DSS recommends the newly eligible worker with the saved starting price');
      await workerCard.locator('.js-select-worker-btn').click();
      await cp.waitForFunction(() => {
        const reviewButton = document.querySelector('#btnContinueToReview');
        return reviewButton && !reviewButton.disabled;
      });
      await cp.locator('#btnContinueToReview').click();
      check(await cp.locator('#guidedPane3').isVisible(), 'Customer reviews the requested service, worker, schedule, and destination');
      await cp.locator('#btnSubmitQuotationRequest').click();
      await cp.waitForURL(url => url.pathname.endsWith('/quotation_requests.php') && url.searchParams.has('id'), { timeout: 20000 });
      fixture.bid = Number(new URL(cp.url()).searchParams.get('id'));
      fixture.fx.services[0] = serviceId;
      check(fixture.bid > 0, 'Customer submits the specific-service request through the browser form');

      let lifecycle = JSON.parse(fixtureCommand('browser_lifecycle_inspect', fixture));
      check(lifecycle.application.approval_status === 'approved' && Number(lifecycle.application.is_active) === 1
        && lifecycle.application.starting_price === expectedStartingPrice.toFixed(2),
        'Service approval, activation, and starting price persist');
      check(lifecycle.booking.status === 'quotation_pending' && lifecycle.booking.accepted_quotation_id === null
        && lifecycle.booking.reservation_confirmed_at === null && lifecycle.quotes.length === 0,
        'Request persists without an offer or appointment reservation');
      check(lifecycle.notifications.some(row => row.dedupe_key === `quote-request:${fixture.bid}`)
        && lifecycle.history.some(row => row.to_status === 'quotation_pending' && row.actor_role === 'customer'),
        'Worker request notification and customer status history persist');

      await wp.goto(`${base}/quotation_requests.php?id=${fixture.bid}`);
      const quotation = wp.locator('#prepare-quotation form');
      await quotation.locator(`input[name="labor[${serviceId}][amount]"]`).fill(expectedStartingPrice.toFixed(2));
      await quotation.locator(`textarea[name="labor[${serviceId}][scope_note]"]`)
        .fill('Synthetic fixed quotation for the newly approved service.');
      await quotation.locator('#offer-duration-hours').fill('1');
      await Promise.all([
        wp.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        quotation.getByRole('button', { name: 'Send Quotation' }).click(),
      ]);
      lifecycle = JSON.parse(fixtureCommand('browser_lifecycle_inspect', fixture));
      if (!(lifecycle.quotes.length === 1 && lifecycle.quotes[0].status === 'offered')) {
        console.log('Quotation submission diagnostic:', (await wp.locator('main').innerText()).slice(0, 2600));
      }
      check(lifecycle.booking.status === 'quotation_pending' && lifecycle.booking.reservation_confirmed_at === null
        && lifecycle.quotes.length === 1 && lifecycle.quotes[0].status === 'offered'
        && lifecycle.quotes[0].total_amount === expectedStartingPrice.toFixed(2),
        'Worker publishes an itemized fixed quotation without reserving the appointment');
      check(lifecycle.notifications.some(row => row.dedupe_key === `quotation:${lifecycle.quotes[0].id}:offered`)
        && lifecycle.history.some(row => row.to_status === 'quotation_pending' && row.actor_role === 'worker'),
        'Customer quotation notification and worker history persist');

      await cp.goto(`${base}/quotation_requests.php?id=${fixture.bid}`);
      await Promise.all([
        cp.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        cp.getByRole('button', { name: 'Accept quotation and reserve appointment' }).click(),
      ]);
      lifecycle = JSON.parse(fixtureCommand('browser_lifecycle_inspect', fixture));
      const acceptedBookingStatus = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
      if (!(lifecycle.booking.status === 'accepted' && lifecycle.quotes[0]?.status === 'accepted')) {
        console.log('Quotation acceptance diagnostic:', JSON.stringify({
          booking: lifecycle.booking,
          quote: lifecycle.quotes[0],
          statusApi: { status: acceptedBookingStatus.status, accepted_quotation_id: acceptedBookingStatus.accepted_quotation_id },
          page: (await cp.locator('main').innerText()).slice(0, 1800),
        }));
      }
      check(lifecycle.booking.status === 'accepted' && Number(lifecycle.booking.accepted_quotation_id) === Number(lifecycle.quotes[0].id)
        && lifecycle.booking.reservation_confirmed_at !== null && lifecycle.quotes[0].status === 'accepted',
        'Customer accepts the exact quotation and appointment reservation persists');
      check(lifecycle.notifications.some(row => row.dedupe_key === `quotation:${lifecycle.quotes[0].id}:accepted`)
        && lifecycle.history.some(row => row.to_status === 'accepted' && row.actor_role === 'customer'),
        'Worker acceptance notification and customer status history persist');
      check(await cp.getByText('Confirmed appointment:', { exact: false }).count() > 0,
        'Customer refresh reflects the reserved appointment');
      await wp.goto(`${base}/quotation_requests.php?id=${fixture.bid}`);
      check(await wp.getByText('Confirmed appointment:', { exact: false }).count() > 0,
        'Worker refresh reflects the customer-approved appointment');
      await wp.goto(`${base}/worker/calendar.php`);
      const calendarEvents = JSON.parse(await wp.locator('#workerCalendarEvents').textContent());
      const calendarBooking = calendarEvents.find(event => String(event.id) === String(fixture.bid));
      check(calendarBooking && calendarBooking.start.startsWith(requestDate),
        'Worker calendar reflects the reserved appointment at the customer-selected date');
      await ap.goto(`${base}/admin/bookings.php?q=${fixture.bid}`);
      const adminRow = ap.locator('tbody tr').filter({ hasText: `#${fixture.bid}` });
      check(await adminRow.count() === 1 && (await adminRow.innerText()).includes('Specific Quote')
        && (await adminRow.innerText()).includes(`Agreed ₱${expectedStartingPrice.toFixed(2)}`),
        'Administrator bookings panel reflects the accepted service and agreed quotation amount');
      check(fixtureCommand('browser_schedule_today', fixture).includes('BROWSER_SCHEDULE_READY'),
        'Controlled appointment-day fixture enables time-dependent travel checks');
    }
    const outsiderStatus = await outsider.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`);
    check(outsiderStatus.status() === 403, 'Foreign customer cannot read travel status');

    await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
    const csrf = await worker.request.post(`${base}/api/booking.php`, { form: { action: 'start_travel', id: String(fixture.bid), csrf_token: 'bad' } });
    check(csrf.status() === 403, 'Travel API rejects invalid CSRF in Edge session');
    if (await wp.getByRole('button', { name: 'Request Customer Readiness' }).count() === 0) {
      console.log('Readiness diagnostic:', JSON.stringify({
        page: wp.url(), booking: fixture.bid,
        activeText: (await wp.locator('#activeJobHandoffSection').innerText()).slice(0, 1600),
        travelRegion: await wp.locator('.active-job-flow-area').count()
      }));
    }
    await wp.getByRole('button', { name: 'Request Customer Readiness' }).click();
    await cp.goto(`${base}/customer/tracking.php?id=${fixture.bid}`);
    check(await cp.getByRole('button', { name: 'Confirm Worker Readiness for Departure' }).isVisible(), 'Customer sees independent readiness confirmation');
    await cp.getByRole('button', { name: 'Confirm Worker Readiness for Departure' }).click();
    const before = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
    check(before.travel_auth_status === 'confirmed' && before.travel_started_at === null && before.tracking_eligible === false, 'Confirmation does not start travel or tracking');

    await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
    await wp.getByRole('button', { name: 'Start Travel (Depart)' }).click();
    const departed = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
    check(departed.travel_auth_status === 'departed' && departed.travel_started_at_ms > 0 && departed.tracking_eligible === true, 'Worker departure starts authorized tracking');
    if (arrivalMode) {
      await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
      check(await wp.getByRole('button', { name: 'Confirm arrival with recent GPS' }).isVisible(), 'Worker sees GPS arrival and manual fallback controls');
      check(await wp.getByText('GPS unavailable? Request mutual manual arrival').isVisible(), 'Worker sees documented manual fallback');
      await wp.screenshot({ path: path.join(output, 'worker_arrival.png'), fullPage: true });
      const badArrivalCsrf = await worker.request.post(`${base}/api/booking.php`, { form: { action: 'confirm_worker_arrival', arrival_method: 'gps', id: String(fixture.bid), csrf_token: 'bad' } });
      check(badArrivalCsrf.status() === 403, 'Worker arrival rejects invalid CSRF');
      await cp.goto(`${base}/customer/tracking.php?id=${fixture.bid}`);
      check(await cp.getByRole('button', { name: 'Independently confirm physical arrival' }).isVisible(), 'Customer sees independent arrival control without GPS or PIN');
      await cp.screenshot({ path: path.join(output, 'customer_arrival.png'), fullPage: true });
      const badCustomerCsrf = await customer.request.post(`${base}/api/booking.php`, { form: { action: 'confirm_customer_arrival', id: String(fixture.bid), csrf_token: 'bad' } });
      check(badCustomerCsrf.status() === 403, 'Customer arrival rejects invalid CSRF');
      const outsiderArrivalCsrf = await (await outsider.request.get(`${base}/__phase4a/csrf?token=${env.PHASE4A_BROWSER_TOKEN}`)).json();
      await outsider.request.post(`${base}/api/booking.php`, { form: { action: 'confirm_customer_arrival', id: String(fixture.bid), csrf_token: outsiderArrivalCsrf.csrf_token }, maxRedirects: 0 });
      const stillIndependent = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
      check(!stillIndependent.customer_arrival_confirmed_at, 'Foreign customer with valid CSRF cannot confirm this booking');
      await cp.getByRole('button', { name: 'Independently confirm physical arrival' }).click();
      const customerFirst = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
      check(customerFirst.customer_arrival_confirmed_at && !customerFirst.worker_arrival_confirmed_at && customerFirst.status === 'accepted', 'Customer confirmation alone cannot verify arrival');
      await wp.bringToFront();
      const customerArrivalNotice = wp.getByText('The customer has confirmed you are on-site.', { exact: false });
      await customerArrivalNotice.waitFor({ state: 'visible', timeout: 15000 });
      check(await customerArrivalNotice.isVisible(), 'Worker dashboard shows customer-first arrival feedback without reloading');
      const directArrivalButton = wp.getByRole('button', { name: 'Confirm Arrival', exact: true });
      await directArrivalButton.waitFor({ state: 'visible', timeout: 15000 });
      check(await directArrivalButton.isVisible(), 'Worker can directly confirm after customer preconfirmation');
      const manualArrivalFallback = wp.locator('[data-manual-arrival-fallback]');
      await manualArrivalFallback.waitFor({ state: 'hidden', timeout: 15000 });
      check(await manualArrivalFallback.isHidden(), 'Customer preconfirmation removes the strict GPS-only fallback warning');
      await wp.screenshot({ path: path.join(output, 'worker_customer_first_arrival.png'), fullPage: true });
      const csrfToken = await wp.locator('input[name="csrf_token"]').first().inputValue();
      await cdp.send('Emulation.setGeolocationOverride', { latitude: 10.6775, longitude: 122.9509, accuracy: 10 });
      let outOfRangeFix = null;
      const outOfRangeDeadline = Date.now() + 12000;
      while (Date.now() < outOfRangeDeadline) {
        const location = await (await customer.request.get(`${base}/api/geofence.php?booking_id=${fixture.bid}`)).json();
        if (location.state === 'live' && Math.abs(location.lat - 10.6775) < 0.0001) { outOfRangeFix = location; break; }
        await wp.waitForTimeout(250);
      }
      check(outOfRangeFix !== null, 'Worker uploads a fresh GPS fix after the device location changes');
      await wp.getByRole('button', { name: 'Confirm Arrival', exact: true }).click();
      let arrived = null;
      const arrivalDeadline = Date.now() + 15000;
      while (Date.now() < arrivalDeadline) {
        arrived = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
        if (arrived.status === 'arrived') break;
        await wp.waitForTimeout(250);
      }
      if (arrived?.status !== 'arrived') {
        console.log('Arrival submission diagnostic:', JSON.stringify({
          status: arrived,
          alerts: await wp.locator('.alert-danger').allTextContents(),
          gpsStatus: await wp.locator('#workerGpsStatus').innerText(),
        }));
      }
      check(arrived.status === 'arrived' && arrived.tracking_eligible === false && arrived.mutual_arrival_verified_at
        && arrived.worker_arrival_method === 'manual' && arrived.arrival_method === 'manual' && arrived.arrived_at,
        'Customer-preconfirmed out-of-range GPS falls back to manual arrival and ends tracking');
      await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`, { waitUntil: 'domcontentloaded' });
      check(await wp.getByText('Both parties verified arrival.', { exact: false }).isVisible(), 'Worker sees verified arrival and Phase 4C work gate');
      check(await wp.getByText('Emergency / Safety Withdrawal', { exact: true }).isVisible(), 'Worker retains a post-arrival safety exit');
      await cp.getByText('Mutual Arrival Verified').waitFor({ state: 'visible', timeout: 15000 });
      check(await cp.getByText('Mutual Arrival Verified').isVisible(), 'Open customer tracking page syncs to mutual arrival without manual reload');
      await cp.screenshot({ path: path.join(output, 'customer_arrived.png'), fullPage: true });
      const geoEnded = await (await customer.request.get(`${base}/api/geofence.php?booking_id=${fixture.bid}`)).json();
      check(geoEnded.state === 'tracking_ended', 'Precise location endpoint denies post-arrival tracking');
      await worker.request.post(`${base}/api/booking.php`, { form: { action: 'start', id: String(fixture.bid), csrf_token: csrfToken }, maxRedirects: 0 });
      const noWork = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
      check(noWork.status === 'arrived' && !noWork.started_at, 'Phase 4C work start remains blocked');
      if (!journeyMode) {
        await cp.getByRole('button', { name: 'Acknowledge On-Site Safety' }).click();
        await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        await wp.getByRole('button', { name: 'Acknowledge On-Site Safety' }).click();
        await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        await wp.getByRole('button', { name: 'Start Work', exact: true }).click();
        await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        await wp.setViewportSize({ width: 683, height: 900 });
        const quoteAction = wp.locator('#activeJobHandoffSection .role-worker-quote-action');
        const completionReport = wp.locator('#activeJobHandoffSection .worker-itemized-completion-form');
        const quoteBounds = await quoteAction.boundingBox();
        const completionBounds = await completionReport.boundingBox();
        check(quoteBounds !== null && quoteBounds.height <= 64
          && completionBounds !== null && completionBounds.width > 300 && completionBounds.width > quoteBounds.width,
          'Accepted quotation button stays compact and completion form spans the worker card at tablet width');
        await wp.screenshot({ path: path.join(output, 'worker-in-progress-layout.png'), fullPage: true });
      }
      if (journeyMode) {
        await cp.getByRole('button', { name: 'Acknowledge On-Site Safety' }).click();
        await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        await wp.getByRole('button', { name: 'Acknowledge On-Site Safety' }).click();
        const safe = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
        check(safe.safety_verified_at && !safe.work_started_at, 'Independent safety acknowledgments permit but do not start work');
        await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        await wp.getByRole('button', { name: 'Start Work', exact: true }).click();
        const started = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
        check(started.status === 'in_progress' && started.work_started_at, 'Worker starts authorized work after mutual safety');

        await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        await wp.setViewportSize({ width: 683, height: 900 });
        const quoteAction = wp.locator('#activeJobHandoffSection .role-worker-quote-action');
        const completionReport = wp.locator('#activeJobHandoffSection .worker-itemized-completion-form');
        const quoteBounds = await quoteAction.boundingBox();
        const completionBounds = await completionReport.boundingBox();
        check(quoteBounds !== null && quoteBounds.height <= 64
          && completionBounds !== null && completionBounds.width > 300 && completionBounds.width > quoteBounds.width,
          'Accepted quotation button stays compact and completion form spans the worker card at tablet width');
        await wp.screenshot({ path: path.join(output, 'worker-in-progress-layout.png'), fullPage: true });
        await wp.setViewportSize({ width: 1280, height: 900 });

        await wp.goto(`${base}/quotation_requests.php?id=${fixture.bid}#on-site-variation`);
        const variation = wp.locator('#on-site-variation');
        check(await variation.locator('input[name="on_site_variation"]').count() === 1,
          'Worker sees on-site variation with locked appointment');
        await variation.locator('textarea[name="revision_note"]').fill('Add a worker-supplied replacement part after on-site inspection.');
        await variation.locator('input[name="duration_minutes"]').fill('60');
        await variation.locator(`input[name="labor[${fixture.fx.services[0]}][amount]"]`).fill('500');
        await variation.locator('#add-rev-material').click();
        await variation.locator('select[name="materials[0][service_id]"]').selectOption(String(fixture.fx.services[0]));
        await variation.locator('input[name="materials[0][description]"]').fill('Replacement fitting');
        await variation.locator('input[name="materials[0][quantity]"]').fill('1');
        await variation.locator('input[name="materials[0][unit]"]').fill('piece');
        await variation.locator('input[name="materials[0][unit_amount]"]').fill('100.123');
        await variation.getByRole('button', { name: 'Send variation for customer approval' }).click();
        await wp.locator('.alert-danger').first().waitFor();
        check(await wp.locator('#on-site-variation input[name="materials[0][unit_amount]"]').inputValue() === '100.123'
          && await wp.locator('#on-site-variation textarea[name="revision_note"]').inputValue() === 'Add a worker-supplied replacement part after on-site inspection.'
          && await wp.locator(`#on-site-variation input[name="labor[${fixture.fx.services[0]}][amount]"]`).inputValue() === '500',
          'Rejected variation keeps valid scope, labor and material entries for correction');
        await wp.locator('#on-site-variation input[name="materials[0][unit_amount]"]').fill('100');
        await variation.getByRole('button', { name: 'Send variation for customer approval' }).click();
        await wp.getByText('Version 2', { exact: false }).first().waitFor();
        check(await wp.getByText('Version 2', { exact: false }).count() > 0,
          'Worker publishes itemized on-site variation');
        await cp.goto(`${base}/quotation_requests.php?id=${fixture.bid}`);
        const approveVariation = cp.getByRole('button', { name: 'Approve on-site variation and updated price' });
        check(await approveVariation.isVisible(), 'Customer can independently approve on-site variation after departure');
        check(await cp.getByText('Replacement fitting', { exact: false }).count() > 0,
          'Customer sees added material and revised fixed price before approval');
        await cp.screenshot({ path: path.join(output, 'customer-variation-review.png'), fullPage: true });
        await approveVariation.click();
        const varied = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
        check(varied.status === 'in_progress' && varied.work_started_at === started.work_started_at,
          'Approved variation retains active work and historical start evidence');

        await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        const completion = wp.locator('form:has(input[name="action"][value="submit_completion_report"])');
        check(await completion.isVisible(), 'Worker sees itemized completion form for approved agreement');
        await completion.locator(`select[name="service_outcomes[${fixture.fx.services[0]}][status]"]`).selectOption('completed');
        await completion.locator('textarea[name="completion_notes"]').fill('Service and approved replacement fitting completed.');
        await completion.getByRole('button', { name: 'Submit Itemized Completion Report' }).click();
        const submitted = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
        check(submitted.completion_status === 'submitted' && submitted.status === 'in_progress',
          'Completion submission does not auto-confirm work');
        await cp.goto(`${base}/customer/tracking.php?id=${fixture.bid}`);
        await cp.getByRole('button', { name: 'Confirm Itemized Job Completion' }).click();
        const completed = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
        check(completed.status === 'completed' && completed.completion_status === 'confirmed',
          'Customer independently confirms completion');

        await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        check((await wp.locator('main').innerText()).includes('Final payable amount established automatically'),
          'Specific-quote completion establishes the agreed cash settlement automatically');
        await cp.goto(`${base}/customer/tracking.php?id=${fixture.bid}`);
        check(await cp.getByText('Final payable amount established automatically', { exact: false }).isVisible(),
          'Customer sees the established cash settlement');
        await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        const cash = wp.locator('form:has(input[name="action"][value="record_cash"]):visible').first();
        check(await cash.isVisible(), 'Worker can report positive cash received');
        await cash.getByRole('button', { name: 'Record Cash Received' }).click();
        await cp.goto(`${base}/customer/tracking.php?id=${fixture.bid}`);
        await cp.getByRole('button', { name: /Confirm Worker Received/ }).click();
        await cp.getByText('Cash payment mutually acknowledged', { exact: false }).first().waitFor({ timeout: 5000 }).catch(() => {});
        check(await cp.getByText('Cash payment mutually acknowledged', { exact: false }).isVisible(),
          'Customer cash acknowledgment is independent and visible');

        const customerReview = cp.locator('form:has(input[name="action"][value="submit_specific_review"])');
        await customerReview.locator('textarea[name="comment"]').fill('Synthetic customer review after completed work.');
        await customerReview.getByRole('button', { name: 'Submit Review' }).click();
        await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
        check(!await wp.getByText('Synthetic customer review after completed work.').count(),
          'Worker cannot see unpublished customer feedback');
        const workerReview = wp.locator('form:has(input[name="action"][value="submit_specific_review"])');
        await workerReview.locator('textarea[name="comment"]').fill('Synthetic worker review after completed work.');
        await workerReview.getByRole('button', { name: 'Submit Review' }).click();
        await cp.goto(`${base}/customer/tracking.php?id=${fixture.bid}`);
        check(await cp.getByText('Synthetic worker review after completed work.').isVisible(),
          'Both reviews publish only after independent submissions');
        await cp.screenshot({ path: path.join(output, 'customer-completed-review.png'), fullPage: true });

        const reports = JSON.parse(fixtureCommand('browser_report_inspect', fixture));
        await wp.goto(`${base}/worker/reports.php`);
        const reportCards = wp.locator('[data-worker-report-metrics] .kpi-card');
        const reportNumber = async label => Number(await reportCards.filter({ hasText: label }).locator('.kpi-value').innerText());
        const displayedCompleted = await reportNumber('Jobs Completed');
        const displayedCancelled = await reportNumber('Cancelled Jobs');
        check(displayedCompleted === Number(reports.worker.completed)
          && displayedCancelled === Number(reports.worker.cancelled),
          'Worker completed and cancelled report counts match independent database totals');
        const completedMetric = reportCards.filter({ hasText: 'Jobs Completed' });
        check((await completedMetric.locator('.kpi-change').innerText()).includes(`${reports.worker.active} currently active`),
          'Worker active-job count matches the database');
        const ratingMetric = reportCards.filter({ hasText: 'Avg Rating' });
        check(Number((Number((await ratingMetric.locator('.kpi-value').innerText()).replace(/[^\d.]/g, '')).toFixed(1)))
            === Number(Number(reports.reviews.average_rating).toFixed(1))
          && (await ratingMetric.locator('.kpi-change').innerText()).includes(`From ${reports.reviews.review_count} reviews`),
          'Worker average rating and review count match published database reviews');
        const paymentCards = wp.locator('.worker-payment-summary-card');
        check(Number((await paymentCards.nth(0).locator('.kpi-value').innerText()).replace(/[^\d.]/g, '')) === Number(reports.payments.confirmed_total)
          && (await paymentCards.nth(0).innerText()).includes(`${reports.payments.confirmed_count} confirmed`),
          'Worker confirmed cash earnings match independently summed payment acknowledgments');
        check(Number((await paymentCards.nth(1).locator('.kpi-value').innerText()).replace(/[^\d.]/g, '')) === Number(reports.payments.pending_count)
          && (await paymentCards.nth(1).innerText()).includes(`₱${Number(reports.payments.pending_amount).toFixed(2)} awaiting customer response`)
          && (await paymentCards.nth(2).innerText()).includes(`${reports.payments.disputed_count} disputed`),
          'Worker pending and disputed cash summaries match database records');
        const completedRows = wp.locator('#completed-jobs tbody tr');
        check(await completedRows.count() === Number(reports.worker.completed)
          && (await completedRows.first().innerText()).includes(`Agreed ₱${Number(reports.booking.total_amount).toFixed(2)}`)
          && (await completedRows.first().innerText()).includes(`Confirmed: ₱${Number(reports.payments.confirmed_total).toFixed(2)}`),
          'Worker completed-job history shows the agreed amount and mutually confirmed cash');
        const jobsChart = wp.locator('.worker-jobs-bars[role="img"]');
        await jobsChart.waitFor();
        const chartValues = await jobsChart.locator('.worker-jobs-bar-column strong').allInnerTexts();
        check(chartValues.length > 0 && chartValues.reduce((sum, value) => sum + Number(value), 0) === Number(reports.worker.completed)
          && Number(reports.months.reduce((sum, month) => sum + Number(month.jobs), 0)) === Number(reports.worker.completed),
          'Rendered worker jobs chart is nonempty and its monthly totals match database rows');
        await wp.goto(`${base}/worker/reports.php?payment_status=confirmed#earnings-history`);
        check(await wp.locator('#earnings-history tbody tr').count() === Number(reports.payments.confirmed_count),
          'Confirmed cash status-filtered history displays exactly the confirmed database records');
        await wp.goto(`${base}/worker/reports.php?payment_status=disputed#earnings-history`);
        check(await wp.locator('#earnings-history tbody tr').count() === Number(reports.payments.disputed_count),
          'Disputed cash filter displays exactly the disputed database records');

        await ap.goto(`${base}/admin/dashboard.php`);
        const totalBookingCard = ap.locator('.kpi-card').filter({ hasText: 'Total Bookings' }).first();
        const completedAdminCard = ap.locator('.kpi-card').filter({ hasText: 'Completed Services' }).first();
        check(Number((await totalBookingCard.locator('.kpi-value').innerText()).replace(/,/g, '')) === Number(reports.admin.total_bookings)
          && Number((await completedAdminCard.locator('.kpi-value').innerText()).replace(/,/g, '')) === Number(reports.admin.completed),
          'Administrator total and completed booking statistics match independent database counts');
        check((await totalBookingCard.locator('.kpi-change').innerText()).includes(`${reports.admin.active_jobs} active`)
          && (await totalBookingCard.locator('.kpi-change').innerText()).includes(`${reports.admin.pending} pending`),
          'Administrator pending and active booking statistics match independent database counts');
        console.log('EDGE_CDP_PHASE6_FULL_JOURNEY_PASS');
      } else {
      await cp.getByText('Report Unsafe Conditions / Emergency Withdrawal', { exact: true }).click();
      await cp.locator('form:has(input[value="emergency_withdraw"]) textarea[name="reason"]').fill('Customer needs an immediate safety withdrawal after arrival.');
      await cp.getByRole('button', { name: 'Confirm Emergency Withdrawal' }).click();
      const safelyEnded = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
      check(safelyEnded.status === 'cancelled' && safelyEnded.mutual_arrival_verified_at === arrived.mutual_arrival_verified_at && safelyEnded.travel_started_at_ms === departed.travel_started_at_ms, 'Post-arrival safety exit preserves arrival and departure evidence');
      console.log('EDGE_CDP_PHASE4B_ARRIVAL_PASS');
      }
    } else {
    const badEtaCsrf = await worker.request.post(`${base}/api/booking.php`, { form: { action: 'report_travel_eta', id: String(fixture.bid), remaining_minutes: '46', csrf_token: 'bad' } });
    check(badEtaCsrf.status() === 403, 'Worker ETA update rejects invalid CSRF');
    await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
    await wp.locator('input[name="remaining_minutes"]').fill('46');
    await wp.getByRole('button', { name: 'Update arrival estimate' }).click();
    const eta = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
    check(eta.reported_expected_arrival_at && eta.original_expected_arrival_at && eta.delay_notified_at, 'Worker ETA update retains baseline and sends substantial-delay notice');
    fs.mkdirSync(output, { recursive: true });
    await wp.goto(`${base}/worker/dashboard.php?booking_id=${fixture.bid}`);
    await wp.screenshot({ path: path.join(output, 'worker_departed.png'), fullPage: true });
    await cp.goto(`${base}/customer/tracking.php?id=${fixture.bid}`);
    await cp.screenshot({ path: path.join(output, 'customer_tracking.png'), fullPage: true });
    check(await cp.getByText('Emergency / Safety Withdrawal', { exact: true }).isVisible(), 'Customer safety exit visible during travel');
    check(await cp.locator('#specificReportedEta').innerText().then(text => text.includes('Latest worker-reported arrival')), 'Customer tracking shows worker-reported ETA');
    check(fixtureCommand('browser_make_overdue', fixture).includes('BROWSER_CONTROL_APPLIED'), 'Synthetic browser clock reaches customer remedy window');
    await cp.reload();
    check(await cp.getByRole('button', { name: 'Request rescheduling' }).isVisible(), 'Customer sees overdue arrival remedies');
    const badRemedyCsrf = await customer.request.post(`${base}/api/booking.php`, { form: { action: 'choose_delay_remedy', delay_choice: 'cancel', id: String(fixture.bid), reason: 'Synthetic overdue cancellation.', csrf_token: 'bad' } });
    check(badRemedyCsrf.status() === 403, 'Customer delay remedy rejects invalid CSRF');
    await cp.locator('form:has(input[value="request_reschedule"]) textarea[name="reason"]').fill('Please propose a mutually agreed new appointment.');
    await cp.getByRole('button', { name: 'Request rescheduling' }).click();
    const afterRequest = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
    check(afterRequest.status === 'accepted' && afterRequest.tracking_eligible, 'Rescheduling request leaves agreement and travel active');
    check(fixtureCommand('browser_suspend_worker', fixture).includes('BROWSER_CONTROL_APPLIED'), 'Synthetic worker suspension requires assisted safety exit');
    const outsiderCsrf = await (await outsider.request.get(`${base}/__phase4a/csrf?token=${env.PHASE4A_BROWSER_TOKEN}`)).json();
    check(typeof outsiderCsrf.csrf_token === 'string' && outsiderCsrf.csrf_token.length >= 32, 'Foreign customer has a valid independent CSRF token');
    const foreignEmergency = await outsider.request.post(`${base}/api/booking.php`, { form: { action: 'emergency_withdraw', id: String(fixture.bid), reason: 'Foreign customer cannot withdraw this booking.', csrf_token: outsiderCsrf.csrf_token }, maxRedirects: 0 });
    const stillAccepted = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
    check(foreignEmergency.status() === 302 && stillAccepted.status === 'accepted', 'Foreign customer with valid CSRF cannot withdraw another booking');
    await ap.goto(`${base}/admin/bookings.php?q=Synthetic%20Phase4A`);
    check(await ap.getByText('Assisted safety withdrawal', { exact: true }).isVisible(), 'Administrator can open assisted safety withdrawal');
    const badAdminCsrf = await admin.request.post(`${base}/api/booking.php`, { form: { action: 'emergency_withdraw', id: String(fixture.bid), reason: 'Synthetic assisted safety request.', csrf_token: 'bad' } });
    check(badAdminCsrf.status() === 403, 'Administrator safety action rejects invalid CSRF');
    await ap.getByText('Assisted safety withdrawal', { exact: true }).click();
    await ap.locator('form:has(input[value="emergency_withdraw"]) textarea[name="reason"]').fill('Suspended worker requested administrator assisted safety withdrawal.');
    await ap.screenshot({ path: path.join(output, 'admin_assisted.png'), fullPage: true });
    await ap.getByRole('button', { name: 'Record assisted withdrawal' }).click();
    const ended = await (await customer.request.get(`${base}/api/booking_status.php?id=${fixture.bid}`)).json();
    check(ended.status === 'cancelled' && ended.tracking_eligible === false && ended.travel_started_at_ms === departed.travel_started_at_ms, 'Administrator withdrawal ends tracking while preserving departure evidence');
    const inspected = JSON.parse(fixtureCommand('browser_inspect', fixture));
    check(inspected.admin_audit_events === 1 && inspected.notices === 3, 'Administrator action records one audit event and three deduplicated notices');
    const geo = await (await customer.request.get(`${base}/api/geofence.php?booking_id=${fixture.bid}`)).json();
    check(geo.state === 'tracking_ended', 'Location endpoint denies post-withdrawal tracking');
    await cp.screenshot({ path: path.join(output, 'customer_withdrawn.png'), fullPage: true });
    console.log('EDGE_CDP_PHASE4A_TRAVEL_PASS');
    }
    for (const context of [worker, customer, outsider, admin]) {
      for (const cookie of await context.cookies()) {
        if (cookie.name.includes('SESSID') && /^[a-zA-Z0-9,-]{16,128}$/.test(cookie.value)) sessionIds.push(cookie.value);
      }
    }
  } catch (error) {
    failed = new Error(`${error.message}; PHP server: ${serverError.slice(-1600).replace(/token=[^&\s]+/g, 'token=[redacted]')}`);
  } finally {
    if (browser) await browser.close();
    if (server) server.kill();
    for (const id of sessionIds) {
      for (const baseDir of [sessionDir, path.join(root, 'storage', 'private', 'sessions')]) {
        if (!baseDir) continue;
        const sessionFile = path.join(baseDir, `sess_${id}`);
        if (fs.existsSync(sessionFile)) fs.unlinkSync(sessionFile);
      }
    }
    if (sessionDir && path.resolve(sessionDir).startsWith(path.resolve(os.tmpdir()) + path.sep)
        && path.basename(sessionDir).startsWith('fixitpro-phase4a-sessions-')) {
      for (const name of fs.readdirSync(sessionDir)) {
        if (/^sess_[a-zA-Z0-9,-]{16,128}$/.test(name)) fs.unlinkSync(path.join(sessionDir, name));
      }
      fs.rmdirSync(sessionDir);
    }
    if (fixture) {
      try { check(fixtureCommand('browser_cleanup', fixture).includes('BROWSER_FIXTURE_RESTORED'), 'Browser fixture rows and trigger fingerprints restored'); }
      catch (error) { failed = failed ? new Error(`${failed.message}; ${error.message}`) : error; }
    }
  }
  if (failed) throw failed;
  fs.writeFileSync(path.join(output, 'evidence.json'), JSON.stringify({
    browser: browserProduct, database: 'skilledworker_backupdb_test', port: 3307,
    checks: passed, screenshots: journeyMode
      ? ['worker_arrival.png', 'customer_arrival.png', 'customer_arrived.png', 'customer-variation-review.png', 'customer-completed-review.png']
      : arrivalMode ? ['worker_arrival.png', 'customer_arrival.png', 'customer_arrived.png']
        : ['worker_departed.png', 'customer_tracking.png', 'customer_withdrawn.png', 'admin_assisted.png'],
    fixture_restored: true,
  }, null, 2) + '\n');
})().catch(error => { console.error(error.stack || error); process.exitCode = 1; });
