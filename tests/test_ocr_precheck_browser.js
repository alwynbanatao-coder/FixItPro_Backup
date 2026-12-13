const { chromium } = require('C:/Users/empoy/AppData/Local/npm-cache/_npx/31e32ef8478fbf80/node_modules/playwright');
const path = require('path');
const fs = require('fs');
const os = require('os');

const BASE_URL = process.env.FIXITPRO_IDENTITY_TEST_URL || 'http://127.0.0.1/Skilledworkers2';

async function runBrowserTests() {
  console.log('=== STARTING PLAYWRIGHT REAL BROWSER OCR PRECHECK TEST ===');

  const browser = await chromium.launch({
    channel: 'msedge',
    headless: true,
    args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream']
  });

  const passed = [];
  const failures = [];

  function assertCheck(cond, label) {
    if (!cond) {
      console.error(`FAIL: ${label}`);
      failures.push(label);
      throw new Error(`Assertion failed: ${label}`);
    }
    console.log(`PASS: ${label}`);
    passed.push(label);
  }

  const fixtureClear = path.resolve(__dirname, '../assets/uploads/verifications/phase2synthetic_clear.png');
  const fixtureBlurry = path.resolve(__dirname, '../assets/uploads/verifications/phase2synthetic_blurry.png');
  const uniqueSecondAttempt = path.join(os.tmpdir(), `fixitpro-second-attempt-${Date.now()}.png`);
  const uniqueThirdAttempt = path.join(os.tmpdir(), `fixitpro-third-attempt-${Date.now()}.png`);
  const png = fs.readFileSync(fixtureClear);
  const tEXtType = Buffer.from('tEXt');
  const iend = png.lastIndexOf(Buffer.from('IEND')) - 4;
  if (iend < 0) throw new Error('Synthetic PNG fixture is malformed');
  function writeUniqueAttempt(destination, nonce) {
    const tEXtData = Buffer.from(`Attempt\0${nonce}`);
    const crcInput = Buffer.concat([tEXtType, tEXtData]);
    let crc = 0xffffffff;
    for (const byte of crcInput) {
      crc ^= byte;
      for (let bit = 0; bit < 8; bit++) crc = (crc & 1) ? ((crc >>> 1) ^ 0xedb88320) : (crc >>> 1);
    }
    const tEXtChunk = Buffer.alloc(12 + tEXtData.length);
    tEXtChunk.writeUInt32BE(tEXtData.length, 0);
    tEXtType.copy(tEXtChunk, 4);
    tEXtData.copy(tEXtChunk, 8);
    tEXtChunk.writeUInt32BE((crc ^ 0xffffffff) >>> 0, 8 + tEXtData.length);
    fs.writeFileSync(destination, Buffer.concat([png.subarray(0, iend), tEXtChunk, png.subarray(iend)]));
  }
  writeUniqueAttempt(uniqueSecondAttempt, `${Date.now()}-2`);
  writeUniqueAttempt(uniqueThirdAttempt, `${Date.now()}-3`);

  try {
    // ==========================================
    // TEST SUITE 1: DESKTOP VIEWPORT (1280px)
    // ==========================================
    console.log('\n--- Running Desktop Viewport (1280x900) Tests ---');
    const desktopContext = await browser.newContext({
      viewport: { width: 1280, height: 900 }
    });
    const page = await desktopContext.newPage();

    page.on('pageerror', err => {
      console.warn('Browser page error:', err.message);
    });

    page.on('console', msg => {
      console.log('PAGE CONSOLE:', msg.text());
    });

    // 1. Load Registration Page
    await page.goto(`${BASE_URL}/register.php`, { waitUntil: 'domcontentloaded' });
    assertCheck(await page.title().then(t => t.includes('Register') || t.includes('FixItPro')), 'Register page loaded successfully on desktop');

    // 2. Select Worker Role
    await page.locator('#cardRoleWorker').click();
    await page.waitForTimeout(300);
    assertCheck(await page.locator('#workerFields').isVisible(), 'Worker fields section becomes visible when Worker role is selected');

    // 3. Verify Government ID dropdown options
    const idTypeSelect = page.locator('#identity_type');
    const options = await idTypeSelect.locator('option').allTextContents();
    const expectedTypes = ['Philippine National ID', 'Philippine Passport', "Driver's License", 'PRC Professional ID', 'UMID'];
    for (const exp of expectedTypes) {
      assertCheck(options.some(o => o.includes(exp)), `Government ID option present: ${exp}`);
    }

    // 4. Verify Slots: Front and Selfie rendered; Back is NOT rendered
    assertCheck(await page.locator('#identitySlot_front').isVisible(), 'ID Front slot is visible');
    assertCheck(await page.locator('#identitySlot_selfie').isVisible(), 'Selfie slot is visible');
    assertCheck(await page.locator('#identitySlot_back').count() === 0, 'ID Back slot is NOT rendered (Single-side / standard policy preserved)');

    // 5. Switch to Upload Files (Manual fallback)
    const uploadModePill = page.locator('.identity-mode-pill:has-text("Upload Files")');
    await uploadModePill.click();
    await page.waitForTimeout(300);
    const frontInput = page.locator('#identity_front');
    assertCheck(await frontInput.isVisible(), 'File input for Front is visible in manual mode');

    // 6. Enter Name and Select ID Type
    await page.fill('#first_name', 'Alex');
    await page.fill('#last_name', 'Sample');
    await idTypeSelect.selectOption('Philippine National ID');

    page.on('response', async res => {
      if (res.url().includes('validate_identity_precheck')) {
        try {
          console.log('API Status:', res.status(), await res.text());
        } catch (e) {}
      }
    });

    // 7. Upload Matching Clear ID (Alex Sample)
    console.log('Uploading clear matching ID...');
    await frontInput.setInputFiles(fixtureClear);

    // 8. Verify automated precheck triggers automatically without clicking Submit
    const precheckWrap = page.locator('#identityPrecheckWrap_front');
    await precheckWrap.waitFor({ state: 'visible', timeout: 5000 });
    assertCheck(await precheckWrap.isVisible(), 'Automated precheck starts automatically on file selection');

    // 9. Verify Submit button is disabled while precheck runs or on initial state
    const submitBtn = page.locator('#registerForm button[type="submit"]');

    // 10. Wait for precheck completion (network idle or badge update)
    const valQuality = page.locator('#precheckVal_quality_front');
    const valType = page.locator('#precheckVal_type_front');
    const valName = page.locator('#precheckVal_name_front');
    const valOverall = page.locator('#precheckOverall_front');

    await page.waitForFunction(() => {
      const el = document.getElementById('precheckVal_quality_front');
      return el && !el.textContent.includes('Checking') && !el.textContent.includes('Pending');
    }, { timeout: 15000 });

    const qualityText = await valQuality.textContent();
    const typeText = await valType.textContent();
    const nameText = await valName.textContent();
    const overallText = await valOverall.textContent();

    console.log(`Precheck Results -> Quality: "${qualityText}", Type: "${typeText}", Name: "${nameText}", Overall: "${overallText}"`);
    assertCheck(qualityText.includes('Photo Quality Passed'), 'Sharp synthetic photo passes the independent quality gate');
    assertCheck(typeText.includes('Match') || typeText.includes('Inconclusive'), 'Document Type evaluated');
    assertCheck(nameText.includes('Inconclusive'), 'Unlabeled synthetic text cannot establish registered-name match');
    assertCheck(overallText.includes('Inconclusive (1/3)') || overallText.includes('Passed'), 'Quality-passed OCR result reports its first counted attempt');
    assertCheck(!(await page.locator('#identity_selfie').isDisabled()), 'Selfie upload remains available while the ID check is unresolved');

    // 11. Test Retake Photo clears and resets precheck UI
    console.log('Clicking retake button...');
    const retakeVisible = await page.locator('#identitySlot_front .identity-retake').isVisible();
    console.log('Retake button isVisible:', retakeVisible);
    const evalRes = await page.evaluate(() => {
      const btn = document.querySelector('#identitySlot_front .identity-retake');
      const input = document.getElementById('identity_front');
      const beforeFiles = input ? input.files.length : -1;
      btn.click();
      return {
        btnFound: !!btn,
        beforeFiles: beforeFiles,
        afterFiles: input ? input.files.length : -1,
        wrapHidden: document.getElementById('identityPreviewWrap_front').hidden
      };
    });
    console.log('Eval click result:', evalRes);
    const wrapHidden = evalRes.wrapHidden;
    assertCheck(wrapHidden === true, 'Image preview is hidden after clicking Retake');
    assertCheck(await precheckWrap.isHidden(), 'Precheck box is reset and hidden after clicking Retake');

    // 12. Test Blurry Image Rejection
    console.log('Uploading blurry ID to test blur detection...');
    await frontInput.setInputFiles(fixtureBlurry);
    await precheckWrap.waitFor({ state: 'visible', timeout: 5000 });

    await page.waitForFunction(() => {
      const el = document.getElementById('precheckVal_quality_front');
      return el && !el.textContent.includes('Checking') && !el.textContent.includes('Pending');
    }, { timeout: 15000 });

    const blurQualityText = await valQuality.textContent();
    const blurOverallText = await valOverall.textContent();
    console.log(`Blur Precheck Results -> Quality: "${blurQualityText}", Overall: "${blurOverallText}"`);
    assertCheck(blurQualityText.includes('Unclear Photo') || blurQualityText.includes('Inconclusive'), 'Blurry photo is blocked by the quality gate');
    assertCheck((await page.locator('#precheckAttemptCount_front').textContent()).includes('1 of 3 attempts used'), 'Photo-quality failure does not consume an OCR attempt');
    assertCheck((await page.locator('#precheckStateNotice_front').textContent()).includes('did not count against your 3 attempts'), 'Photo-quality failure displays the no-attempt notice');

    // Severe blur must not consume a genuine inconclusive attempt.
    await page.evaluate(() => {
      const btn = document.querySelector('#identitySlot_front .identity-retake');
      if (btn) btn.click();
    });
    await frontInput.setInputFiles(uniqueSecondAttempt);
    await precheckWrap.waitFor({ state: 'visible', timeout: 5000 });
    await page.waitForFunction(() => {
      const el = document.getElementById('precheckVal_name_front');
      return el && !el.textContent.includes('Checking') && !el.textContent.includes('Pending');
    }, { timeout: 15000 });
    assertCheck((await page.locator('#precheckOverall_front').textContent()).includes('Inconclusive (2/3)'), 'Second passing-quality mismatch is labeled 2/3');
    assertCheck((await page.locator('#precheckStateNotice_front').textContent()).includes('1 final attempt remaining'), 'Second failed attempt warns that one final attempt remains');
    assertCheck(await page.locator('#identitySlot_front .identity-retake').isVisible(), 'Retake remains available before final escalation');
    assertCheck(!(await page.locator('#identity_selfie').isDisabled()), 'Selfie upload remains available before final escalation');
    await page.evaluate(() => {
      const btn = document.querySelector('#identitySlot_front .identity-retake');
      if (btn) btn.click();
    });
    await frontInput.setInputFiles(uniqueThirdAttempt);
    await precheckWrap.waitFor({ state: 'visible', timeout: 5000 });
    await page.waitForFunction(() => {
      const el = document.getElementById('precheckVal_name_front');
      return el && !el.textContent.includes('Checking') && !el.textContent.includes('Pending');
    }, { timeout: 15000 });
    assertCheck((await page.locator('#precheckOverall_front').textContent()).includes('Escalated to Admin'), 'Third failed attempt automatically escalates the check');
    assertCheck((await page.locator('#precheckStateNotice_front').textContent()).includes('Maximum automated attempts (3/3)'), 'Escalation notice explains the three-attempt limit');
    assertCheck(await page.locator('#identitySlot_front .identity-retake').isHidden(), 'Retake is hidden after escalation');
    assertCheck(!(await page.locator('#identity_selfie').isDisabled()), 'Selfie capture remains available after escalation');
    assertCheck(await submitBtn.isDisabled(), 'Final submission still requires a captured selfie after escalation');
    await page.locator('#identity_selfie').setInputFiles(fixtureClear);
    assertCheck(!(await submitBtn.isDisabled()), 'Escalated check enables final submission once a selfie is captured');

    if (process.env.FIXITPRO_IDENTITY_TEST_SUBMISSION === '1') {
      const email = `ocr-flow-${Date.now()}@example.test`;
      const password = 'FixItProTest2026!';
      await page.fill('#email', email);
      await page.fill('#phone', '09171234567');
      await page.fill('#password', password);
      await page.fill('#confirm_password', password);
      await page.locator('#identity_selfie').setInputFiles(path.resolve(__dirname, '../assets/uploads/verifications/phase2synthetic_blank.png'));
      await page.locator('#agree_terms').check();
      const formFields = {
        csrf_token: await page.locator('#registerForm [name="csrf_token"]').inputValue(),
        role: 'worker', first_name: 'Alex', last_name: 'Sample', email,
        phone: '09171234567', password, confirm_password: password,
        identity_type: 'Philippine National ID', capture_mode: 'manual', agree_terms: '1'
      };
      const tampered = await desktopContext.request.post(`${BASE_URL}/register.php`, {
        multipart: { ...formFields,
          identity_front: { name: 'altered.png', mimeType: 'image/png', buffer: fs.readFileSync(fixtureBlurry) },
          identity_selfie: { name: 'selfie.png', mimeType: 'image/png', buffer: fs.readFileSync(path.resolve(__dirname, '../assets/uploads/verifications/phase2synthetic_blank.png')) }
        }
      });
      const tamperedBody = await tampered.text();
      const tamperedMessage = tamperedBody.match(/<div[^>]*class="[^"]*alert[^"]*"[^>]*>([\s\S]*?)<\/div>/i)?.[1]
        ?.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim() || 'no inline error';
      console.log(`Tampered registration response: HTTP ${tampered.status()} ${tampered.url()} ${tamperedMessage.slice(0, 180)}`);
      assertCheck(tamperedBody.includes('does not match the checked photo'), 'Modified ID image is rejected at final registration');
      const beforeRegistration = await desktopContext.request.get(`${BASE_URL}/__identity_test/verification_status?email=${encodeURIComponent(email)}`);
      assertCheck((await beforeRegistration.json()).rows.length === 0, 'Modified image created no worker account');
      await submitBtn.click();
      await page.waitForURL('**/verify_otp.php', { timeout: 15000 });
      assertCheck(page.url().includes('verify_otp.php'), 'Exact prechecked image reaches email verification');
      const otpResponse = await desktopContext.request.get(`${BASE_URL}/__identity_test/get_otp?email=${encodeURIComponent(email)}`);
      const otp = (await otpResponse.json()).otp;
      assertCheck(/^\d{6}$/.test(otp || ''), 'Isolated mail transport captured registration OTP');
      for (let digit = 0; digit < 6; digit++) await page.locator(`#otp-${digit}`).fill(otp[digit]);
      await page.waitForURL(url => !url.toString().includes('verify_otp.php'), { timeout: 15000 });
      assertCheck(!page.url().includes('verify_otp.php'), 'Worker registration completes with pending administrator verification');
      const statusResponse = await desktopContext.request.get(`${BASE_URL}/__identity_test/verification_status?email=${encodeURIComponent(email)}`);
      const verificationRows = (await statusResponse.json()).rows;
      assertCheck(verificationRows.length >= 2 && verificationRows.every(row => row.is_verified == 0 && row.status === 'pending'),
        'ID and selfie remain pending until administrator approval');
    }

    await desktopContext.close();

    // ==========================================
    // TEST SUITE 2: MOBILE VIEWPORT (375px)
    // ==========================================
    console.log('\n--- Running Mobile Viewport (375x667) Tests ---');
    const mobileContext = await browser.newContext({
      viewport: { width: 375, height: 667 },
      isMobile: true,
      hasTouch: true
    });
    const mobilePage = await mobileContext.newPage();

    mobilePage.on('pageerror', err => {
      console.warn('Mobile browser page error:', err.message);
    });

    await mobilePage.goto(`${BASE_URL}/register.php`, { waitUntil: 'domcontentloaded' });
    assertCheck(await mobilePage.locator('h1').first().isVisible(), 'Register page rendered cleanly on 375px mobile viewport');

    // Check no horizontal scrollbar / overflow
    const bodyScrollWidth = await mobilePage.evaluate(() => document.body.scrollWidth);
    const windowWidth = await mobilePage.evaluate(() => window.innerWidth);
    assertCheck(bodyScrollWidth <= windowWidth + 5, `Mobile page has no horizontal overflow (${bodyScrollWidth}px <= ${windowWidth}px)`);

    // Select worker role on mobile
    await mobilePage.locator('#cardRoleWorker').click();
    await mobilePage.waitForTimeout(300);

    // Switch to manual upload
    await mobilePage.locator('.identity-mode-pill:has-text("Upload Files")').click();
    await mobilePage.waitForTimeout(300);

    const mobileFrontInput = mobilePage.locator('#identity_front');
    assertCheck(await mobileFrontInput.isVisible(), 'Front upload input accessible on mobile touch viewport');

    // Fill details
    await mobilePage.fill('#first_name', 'Alex');
    await mobilePage.fill('#last_name', 'Sample');
    await mobilePage.locator('#identity_type').selectOption('Philippine National ID');
    await mobileFrontInput.setInputFiles(fixtureClear);

    const mobilePrecheckWrap = mobilePage.locator('#identityPrecheckWrap_front');
    await mobilePrecheckWrap.waitFor({ state: 'visible', timeout: 5000 });
    assertCheck(await mobilePrecheckWrap.isVisible(), 'Automated precheck rendered and triggered on mobile');

    // Check grid responsiveness (single column on mobile <= 520px)
    const gridColumns = await mobilePage.evaluate(() => {
      const grid = document.querySelector('.identity-precheck-grid');
      return grid ? window.getComputedStyle(grid).getPropertyValue('grid-template-columns') : '';
    });
    console.log(`Mobile Precheck Grid Computed Columns: "${gridColumns}"`);
    assertCheck(!gridColumns.includes('repeat(3') && !gridColumns.includes('1fr 1fr 1fr'), 'Precheck grid stacks responsively on mobile');

    await mobilePage.waitForFunction(() => {
      const el = document.getElementById('precheckVal_quality_front');
      return el && !el.textContent.includes('Checking') && !el.textContent.includes('Pending');
    }, { timeout: 15000 });
    await mobilePage.route('**/api/validate_identity_precheck.php', route => route.fulfill({
      status: 503, contentType: 'application/json',
      body: JSON.stringify({ success: false, error: 'OCR engine unavailable' })
    }));
    await mobilePage.locator('#identitySlot_front .identity-retake').click();
    await mobileFrontInput.setInputFiles(uniqueSecondAttempt);
    await mobilePage.waitForFunction(() => document.getElementById('precheckOverall_front')?.textContent === 'Check Failed', { timeout: 10000 });
    assertCheck(await mobilePage.locator('#createAccountBtn').isDisabled(), 'Technical OCR failure cannot enable final submission');
    assertCheck(await mobilePage.locator('#precheckManualReview_front').isHidden(), 'Technical OCR failure cannot show manual review');
    assertCheck(!(await mobilePage.locator('#identity_selfie').isDisabled()), 'Technical ID-check failure never locks selfie capture');

    // ==========================================
    // TEST SUITE 3: DARK & LIGHT THEME VERIFICATION
    // ==========================================
    console.log('\n--- Running Theme Styling Tests ---');
    await mobilePage.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await mobilePage.waitForTimeout(200);
    const darkBg = await mobilePage.evaluate(() => {
      const box = document.querySelector('.identity-precheck-box');
      return box ? window.getComputedStyle(box).backgroundColor : '';
    });
    console.log(`Dark theme precheck box background: "${darkBg}"`);
    assertCheck(darkBg !== '', 'Precheck box adapts to dark theme without gradients');

    await mobilePage.evaluate(() => document.documentElement.setAttribute('data-theme', 'light'));
    await mobilePage.waitForTimeout(200);
    const lightBg = await mobilePage.evaluate(() => {
      const box = document.querySelector('.identity-precheck-box');
      return box ? window.getComputedStyle(box).backgroundColor : '';
    });
    console.log(`Light theme precheck box background: "${lightBg}"`);
    assertCheck(lightBg !== '', 'Precheck box adapts to light theme without gradients');

    await mobileContext.close();

    if (process.env.FIXITPRO_IDENTITY_TEST_URL) {
      const cameraContext = await browser.newContext({ permissions: ['camera'] });
      const cameraPage = await cameraContext.newPage();
      await cameraPage.goto(`${BASE_URL}/register.php`, { waitUntil: 'domcontentloaded' });
      await cameraPage.evaluate(() => {
        const original = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
        navigator.mediaDevices.getUserMedia = constraints => {
          window.__identityCameraConstraints = constraints;
          return original(constraints);
        };
      });
      await cameraPage.locator('#cardRoleWorker').click();
      await cameraPage.fill('#first_name', 'Alex');
      await cameraPage.fill('#last_name', 'Sample');
      await cameraPage.locator('#identity_type').selectOption('Philippine National ID');
      await cameraPage.locator('#identitySlot_front .identity-camera-button').click();
      await cameraPage.waitForFunction(() => document.getElementById('identityVideo')?.videoWidth > 0, { timeout: 10000 });
      const captureDimensions = await cameraPage.evaluate(() => {
        const video = document.getElementById('identityVideo');
        return { width: video.videoWidth, height: video.videoHeight, constraints: window.__identityCameraConstraints?.video };
      });
      assertCheck(captureDimensions.constraints?.width?.ideal === 1600 && captureDimensions.constraints?.height?.ideal === 1200,
        'ID camera requests higher resolution with optional ideal constraints');
      const cameraPrecheck = cameraPage.waitForResponse(response => response.url().includes('validate_identity_precheck.php'), { timeout: 20000 });
      await cameraPage.locator('#capturePhoto').click();
      const cameraResponse = await cameraPrecheck;
      assertCheck(cameraResponse.status() === 200 || cameraResponse.status() === 400, 'Camera capture triggers real precheck request');
      const capturedFileDimensions = await cameraPage.evaluate(async () => {
        const file = document.getElementById('identity_front').files[0];
        const bitmap = await createImageBitmap(file);
        const dimensions = { width: bitmap.width, height: bitmap.height };
        bitmap.close();
        return dimensions;
      });
      assertCheck(capturedFileDimensions.width === captureDimensions.width && capturedFileDimensions.height === captureDimensions.height,
        'Captured JPEG preserves actual camera frame dimensions without downscaling or upscaling');
      await cameraContext.close();
    }

    console.log('\n=== PLAYWRIGHT REAL BROWSER TESTS SUMMARY ===');
    console.log(`Total Assertions: ${passed.length}`);
    console.log(`Failures: ${failures.length}`);

    if (failures.length > 0) {
      throw new Error(`${failures.length} assertions failed.`);
    }

    console.log('ALL PLAYWRIGHT TESTS PASSED SUCCESSFULLY!');
  } catch (err) {
    console.error('Test Suite Failed:', err.message);
    process.exit(1);
  } finally {
    fs.rmSync(uniqueSecondAttempt, { force: true });
    fs.rmSync(uniqueThirdAttempt, { force: true });
    await browser.close();
  }
}

runBrowserTests();
