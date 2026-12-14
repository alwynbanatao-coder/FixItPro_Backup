// FixItPro — Worker Government Identity Capture
// Camera images are securely reviewed by an administrator; the browser does not prove liveness.
let identityStream = null;
let identityActiveKind = null;
let identityCameraRequest = 0;
let identityOpener = null;
const identityVideo = document.getElementById('identityVideo');
const identityStatus = document.getElementById('identityCaptureStatus');
const identityType = document.getElementById('identity_type');
const identityCamera = document.getElementById('identityCamera');
const identityForm = document.getElementById('registerForm') || document.getElementById('identityResubmitForm');
const identityModes = document.querySelectorAll('input[name=capture_mode]');
const identityKinds = ['front', 'selfie'];
const previewUrls = {};

// Automated Pre-Check State
let precheckSeq = 0;
const precheckState = {
  front: {
    running: false,
    canSubmit: false,
    file: null,
    manualReview: false,
    mismatch: false,
    status: 'pending',
    attemptCount: 0,
    escalated: false,
    documentType: '',
    firstName: '',
    lastName: ''
  }
};

function frontCheckLocked() {
  return precheckState.front.escalated
    || (precheckState.front.attemptCount >= 3
      && (precheckState.front.status === 'passed' || precheckState.front.status === 'attempt_limit_reached'));
}

function setPrecheckNotice(kind, status, message) {
  const notice = document.getElementById('precheckStateNotice_' + kind);
  if (!notice) return;
  notice.textContent = message || '';
  notice.className = 'precheck-state-notice' + (status ? ' status-' + status : '');
  notice.hidden = !message;
}

function syncFrontAttemptControls() {
  const retake = document.querySelector('#identitySlot_front .identity-retake');
  const retakeLabel = retake ? retake.querySelector('.identity-retake-label') : null;
  const cameraButton = document.querySelector('#identitySlot_front .identity-camera-button');
  const manualUpload = document.querySelector('#identitySlot_front .identity-manual');
  const locked = frontCheckLocked();
  if (retakeLabel) {
    const remaining = Math.max(0, 3 - precheckState.front.attemptCount);
    retakeLabel.textContent = precheckState.front.status === 'inconclusive_retry'
      ? `Retake Photo (${remaining} ${remaining === 1 ? 'try' : 'tries'} left)`
      : 'Retake Photo';
  }
  if (retake) {
    retake.disabled = locked;
    if (locked) retake.hidden = true;
  }
  if (cameraButton) {
    cameraButton.disabled = locked;
    if (locked) cameraButton.hidden = true;
  }
  if (manualUpload && locked) manualUpload.hidden = true;
}

function restoreLockedFrontFile() {
  const input = document.getElementById('identity_front');
  if (!input || !precheckState.front.file) return;
  try {
    const files = new DataTransfer();
    files.items.add(precheckState.front.file);
    input.files = files.files;
    updateIdentityPreview('front');
  } catch (error) {
    console.warn('Could not restore the checked ID photo after escalation.');
  }
}

function formatKind(kind) {
  switch (kind) {
    case 'front': return 'ID Front';
    case 'back': return 'ID Back';
    case 'selfie': return 'Selfie';
    default: return kind;
  }
}

function getCsrfToken() {
  const meta = document.querySelector('meta[name="csrf-token"]');
  if (meta && meta.content) return meta.content;
  const input = document.querySelector('input[name="csrf_token"]');
  return input ? input.value : '';
}

function setIdentityStatus(message, type = 'info') {
  if (!identityStatus) return;
  const textSpan = identityStatus.querySelector('.identity-status-text') || identityStatus;
  if (!message) {
    identityStatus.classList.remove('visible', 'status-info', 'status-warning', 'status-success');
    textSpan.textContent = '';
    return;
  }
  textSpan.textContent = message;
  identityStatus.className = `identity-status-banner visible status-${type}`;
}

function stopIdentityCamera() {
  identityCameraRequest++;
  if (identityStream) identityStream.getTracks().forEach(track => track.stop());
  identityStream = null;
  identityActiveKind = null;
  if (identityVideo) identityVideo.srcObject = null;
  if (identityCamera) identityCamera.hidden = true;
}

function updateSubmitButtonState() {
  const submitBtn = document.getElementById('submitIdentityBtn') || (identityForm ? identityForm.querySelector('button[type=submit]') : null);
  if (!submitBtn) return;
  const submitLabel = document.getElementById('submitIdentityLabel');
  if (submitLabel) {
    submitLabel.textContent = precheckState.front.manualReview
      ? 'Submit checked ID and selfie for review'
      : (submitLabel.dataset.defaultLabel || submitLabel.textContent);
  }

  const roleChoice = document.querySelector('input.role-choice:checked');
  if (roleChoice && roleChoice.value === 'customer') {
    submitBtn.disabled = false;
    return;
  }

  const frontInput = document.getElementById('identity_front');
  const selfieInput = document.getElementById('identity_selfie');
  const hasFront = !!(frontInput && frontInput.files && frontInput.files.length);
  const hasSelfie = !!(selfieInput && selfieInput.files && selfieInput.files.length);
  submitBtn.disabled = precheckState.front.running
    || precheckState.front.canSubmit !== true
    || !hasFront
    || !hasSelfie;
}

function resetPrecheckUI(kind) {
  if (kind !== 'front') return;
  if (frontCheckLocked()) return;
  precheckSeq++;
  precheckState.front.running = false;
  precheckState.front.canSubmit = false;
  precheckState.front.file = null;
  precheckState.front.manualReview = false;
  precheckState.front.mismatch = false;
  precheckState.front.status = 'pending';
  precheckState.front.attemptCount = 0;

  const wrap = document.getElementById('identityPrecheckWrap_' + kind);
  if (wrap) wrap.hidden = true;

  const overall = document.getElementById('precheckOverall_' + kind);
  if (overall) {
    overall.textContent = 'Pending';
    overall.className = 'identity-precheck-overall';
  }

  ['quality', 'type', 'name'].forEach(item => {
    const el = document.getElementById(`precheckVal_${item}_${kind}`);
    if (el) {
      el.textContent = 'Pending';
      el.className = 'precheck-item-val';
      el.removeAttribute('title');
    }
  });

  const msg = document.getElementById('precheckMsg_' + kind);
  if (msg) {
    msg.textContent = '';
    msg.className = 'precheck-message';
  }
  setPrecheckNotice(kind, '', '');
  syncFrontAttemptControls();

  const attemptNotice = document.getElementById('precheckAttemptCount_' + kind);
  if (attemptNotice) {
    attemptNotice.textContent = 'Only new photos that pass the quality check use one of your 3 attempts.';
  }

  const manualPrompt = document.getElementById('precheckManualReview_' + kind);
  if (manualPrompt) manualPrompt.hidden = true;

  const mismatchPrompt = document.getElementById('precheckNameMismatch_' + kind);
  if (mismatchPrompt) mismatchPrompt.hidden = true;

  updateSubmitButtonState();
}

async function runIdentityPrecheck(kind, file) {
  if (kind !== 'front' || !file) return;
  if (frontCheckLocked()) {
    restoreLockedFrontFile();
    setIdentityStatus('The three ID-check attempts are complete. Submit the checked ID and your selfie for administrator review.', 'warning');
    return;
  }

  const wrap = document.getElementById('identityPrecheckWrap_' + kind);
  if (wrap) wrap.hidden = false;

  const selectedType = identityType ? identityType.value.trim() : '';
  if (!selectedType) {
    setIdentityStatus('Please select your Government ID Type first.', 'warning');
    const overall = document.getElementById('precheckOverall_' + kind);
    if (overall) {
      overall.textContent = 'Select ID Type';
      overall.className = 'identity-precheck-overall status-retake_required';
    }
    const msg = document.getElementById('precheckMsg_' + kind);
    if (msg) {
      msg.textContent = 'Please choose your ID type above so we can verify this photo.';
      msg.className = 'precheck-message status-retake_required';
    }
    setPrecheckNotice(kind, 'check_error', 'Select your Government ID type before checking this photo. No attempt has been used.');
    precheckState.front.file = file;
    precheckState.front.canSubmit = false;
    precheckState.front.status = 'check_error';
    updateSubmitButtonState();
    return;
  }

  const currentSeq = ++precheckSeq;
  precheckState.front.running = true;
  precheckState.front.canSubmit = false;
  precheckState.front.file = file;
  updateSubmitButtonState();

  // Set visual indicators to checking/analyzing
  const overall = document.getElementById('precheckOverall_' + kind);
  if (overall) {
    overall.textContent = 'Analyzing…';
    overall.className = 'identity-precheck-overall status-checking';
  }

  ['quality', 'type', 'name'].forEach(item => {
    const el = document.getElementById(`precheckVal_${item}_${kind}`);
    if (el) {
      el.textContent = 'Checking…';
      el.className = 'precheck-item-val status-checking';
      el.removeAttribute('title');
    }
  });

  const msg = document.getElementById('precheckMsg_' + kind);
  if (msg) {
    msg.textContent = 'Analyzing ID photo quality, document type, and registered name…';
    msg.className = 'precheck-message status-checking';
  }

  const attemptNotice = document.getElementById('precheckAttemptCount_' + kind);
  if (attemptNotice) {
    attemptNotice.textContent = `Checking photo. ${precheckState.front.attemptCount} of 3 attempts used.`;
  }
  setPrecheckNotice(kind, 'checking', 'Checking photo quality, Government ID Type, and Registered Name.');

  const manualPrompt = document.getElementById('precheckManualReview_' + kind);
  if (manualPrompt) manualPrompt.hidden = true;

  const mismatchPrompt = document.getElementById('precheckNameMismatch_' + kind);
  if (mismatchPrompt) mismatchPrompt.hidden = true;

  const formData = new FormData();
  formData.append('evidence_kind', kind);
  formData.append('document_type', selectedType);
  formData.append('photo', file);
  formData.append('client_seq', currentSeq);

  const csrf = getCsrfToken();
  if (csrf) formData.append('csrf_token', csrf);

  // If in registration form, send name fields
  const regFirst = document.getElementById('first_name')?.value;
  const regLast = document.getElementById('last_name')?.value;
  if (regFirst) formData.append('first_name', regFirst);
  if (regLast) formData.append('last_name', regLast);

  const metaBaseUrl = document.querySelector('meta[name="base-url"]')?.getAttribute('content');
  const baseUrl = (typeof window !== 'undefined' && typeof window.APP_BASE_URL === 'string')
    ? window.APP_BASE_URL
    : (typeof metaBaseUrl === 'string' ? metaBaseUrl : null);

  try {
    if (baseUrl === null) {
      throw new Error('Application base URL is not configured.');
    }
    const response = await fetch(baseUrl + '/api/validate_identity_precheck.php', {
      method: 'POST',
      body: formData,
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {})
      }
    });

    if (currentSeq !== precheckSeq) return;
    precheckState.front.running = false;

    if (!response.ok) {
      let errText = 'Automated pre-check could not be completed at this time.';
      try {
        const errJson = await response.json();
        if (errJson && errJson.error) errText = errJson.error;
      } catch (e) {}

      if (overall) {
        overall.textContent = 'Check Failed';
        overall.className = 'identity-precheck-overall status-retake_required';
      }
      if (msg) {
        msg.textContent = errText + ' Please retry the photo check.';
        msg.className = 'precheck-message status-retake_required';
      }
      precheckState.front.status = 'check_error';
      precheckState.front.canSubmit = false;
      setPrecheckNotice(kind, 'check_error', `${errText} No attempt was confirmed; retry the photo check.`);
      if (attemptNotice) {
        attemptNotice.textContent = 'The check count could not be confirmed. Retry the photo check when the service is available.';
      }
      ['quality', 'type', 'name'].forEach(item => {
        const el = document.getElementById(`precheckVal_${item}_${kind}`);
        if (el) {
          el.textContent = 'Inconclusive';
          el.className = 'precheck-item-val status-inconclusive';
        }
      });
      precheckState.front.canSubmit = false;
      updateSubmitButtonState();
      return;
    }

    const data = await response.json();
    if (currentSeq !== precheckSeq) return;

    if (!data.success) {
      if (overall) {
        overall.textContent = 'Check Failed';
        overall.className = 'identity-precheck-overall status-retake_required';
      }
      if (msg) {
        msg.textContent = data.error || 'Validation error.';
        msg.className = 'precheck-message status-retake_required';
      }
      precheckState.front.status = 'check_error';
      precheckState.front.canSubmit = false;
      setPrecheckNotice(kind, 'check_error', data.error || 'The ID photo could not be checked. Please retry.');
      if (attemptNotice) {
        attemptNotice.textContent = 'The check count could not be confirmed. Retry the photo check when the service is available.';
      }
      precheckState.front.canSubmit = false;
      updateSubmitButtonState();
      return;
    }

    const resultStatus = ['quality_retry', 'inconclusive_retry', 'duplicate_retry', 'attempt_limit_reached', 'escalated', 'passed', 'check_error'].includes(data.status)
      ? data.status : 'check_error';
    const reportedAttemptCount = Number(data.attempt_count ?? data.attempt);
    precheckState.front.status = resultStatus;
    precheckState.front.attemptCount = Number.isInteger(reportedAttemptCount)
      ? Math.max(0, Math.min(3, reportedAttemptCount)) : 0;
    precheckState.front.canSubmit = data.can_submit === true
      && (resultStatus === 'passed' || resultStatus === 'escalated');
    precheckState.front.manualReview = data.manual_review_available === true;
    precheckState.front.escalated = resultStatus === 'escalated';
    if (resultStatus === 'passed' || resultStatus === 'escalated') {
      precheckState.front.documentType = data.document_type?.selected || identityType?.value || '';
      precheckState.front.firstName = document.getElementById('first_name')?.value || '';
      precheckState.front.lastName = document.getElementById('last_name')?.value || '';
      if (frontCheckLocked()) {
        const firstName = document.getElementById('first_name');
        const lastName = document.getElementById('last_name');
        if (firstName) firstName.readOnly = true;
        if (lastName) lastName.readOnly = true;
      }
    }

    // Quality badge
    const valQuality = document.getElementById('precheckVal_quality_' + kind);
    if (valQuality && data.quality) {
      valQuality.textContent = data.quality.label || 'Inconclusive';
      valQuality.className = 'precheck-item-val status-' + (data.quality.status || 'inconclusive');
    }

    // Document Type badge
    const valType = document.getElementById('precheckVal_type_' + kind);
    if (valType && data.document_type) {
      valType.textContent = data.document_type.label || 'Inconclusive';
      valType.className = 'precheck-item-val status-' + (data.document_type.status || 'inconclusive');
      if (data.document_type.status === 'mismatch' && data.document_type.detected) {
        valType.title = 'Detected: ' + data.document_type.detected;
      }
    }

    // Name badge
    const valName = document.getElementById('precheckVal_name_' + kind);
    if (valName && data.name) {
      let nameText = data.name.label || 'Inconclusive';
      if (data.name.candidate) {
        nameText += ' (' + data.name.candidate + ')';
      }
      valName.textContent = nameText;
      valName.className = 'precheck-item-val status-' + (data.name.status || 'inconclusive');
    }
    if (resultStatus === 'quality_retry' || resultStatus === 'check_error' || resultStatus === 'attempt_limit_reached') {
      [['type', 'Government ID Type'], ['name', 'Registered Name']].forEach(([item, label]) => {
        const element = document.getElementById(`precheckVal_${item}_${kind}`);
        if (element) {
          element.textContent = resultStatus === 'quality_retry' || resultStatus === 'attempt_limit_reached' ? 'Not checked' : 'Unavailable';
          element.className = 'precheck-item-val status-inconclusive';
          element.removeAttribute('title');
        }
      });
    }

    const statusLabels = {
      quality_retry: 'Unclear Photo',
      inconclusive_retry: `Inconclusive (${precheckState.front.attemptCount}/3)`,
      duplicate_retry: 'Photo Already Checked',
      attempt_limit_reached: 'Attempt Limit Reached',
      escalated: 'Manual Review Available',
      passed: 'Passed',
      check_error: 'Check Failed'
    };
    if (overall) {
      overall.textContent = statusLabels[resultStatus];
      overall.className = 'identity-precheck-overall status-' + resultStatus;
    }

    const failedLabels = [];
    if (data.failed_checks?.government_id_type) failedLabels.push('Government ID Type');
    if (data.failed_checks?.registered_name) failedLabels.push('Registered Name');
    const failedSummary = failedLabels.length ? failedLabels.join(' / ') : 'Government ID Type / Registered Name';
    let noticeText = data.guidance || 'Review the ID photo check result.';
    if (resultStatus === 'quality_retry') {
      noticeText = 'Photo was too blurry or had glare. This did not count against your 3 attempts—please retake a clearer, well-lit photo.';
    } else if (resultStatus === 'duplicate_retry') {
      noticeText = 'This photo was already checked and does not use another attempt. Please provide a new clear photo to continue.';
    } else if (resultStatus === 'attempt_limit_reached') {
      noticeText = 'All three passing-quality ID checks are already used. Continue with the ID photo that was checked; no further OCR attempts are available.';
    } else if (resultStatus === 'inconclusive_retry' && precheckState.front.attemptCount === 1) {
      noticeText = `Attempt 1 of 3 failed: ${failedSummary} did not match. You have 2 attempts remaining before manual review becomes available.`;
    } else if (resultStatus === 'inconclusive_retry' && precheckState.front.attemptCount === 2) {
      noticeText = `Attempt 2 of 3 failed: ${failedSummary} did not match. You have 1 final attempt remaining. If it also fails, you can submit the checked ID and selfie for manual review.`;
    } else if (resultStatus === 'escalated') {
      noticeText = 'Three qualifying ID checks failed automated matching. You may now submit this checked ID with your selfie for administrator review. It is not in the admin queue until you submit.';
    } else if (resultStatus === 'passed') {
      noticeText = 'All checks passed. Your ID is ready for submission.';
    }
    setPrecheckNotice(kind, resultStatus, noticeText);
    if (attemptNotice) {
      attemptNotice.textContent = resultStatus === 'quality_retry'
        ? `${precheckState.front.attemptCount} of 3 attempts used. Photo-quality retries do not count.`
        : `${precheckState.front.attemptCount} of 3 attempts used.`;
    }

    if (msg) {
      msg.textContent = data.guidance || '';
      msg.className = 'precheck-message status-' + resultStatus;
    }

    if (manualPrompt) manualPrompt.hidden = !(precheckState.front.manualReview && precheckState.front.canSubmit);

    if (mismatchPrompt) {
      mismatchPrompt.hidden = (data.name?.status !== 'mismatch');
    }

    precheckState.front.mismatch = (data.document_type?.status === 'mismatch' || data.name?.status === 'mismatch');
    precheckState.front.checkedName = ((document.getElementById('first_name')?.value || '') + ' ' + (document.getElementById('last_name')?.value || '')).trim().toLowerCase();

    syncFrontAttemptControls();
    updateSubmitButtonState();
  } catch (err) {
    if (currentSeq !== precheckSeq) return;
    precheckState.front.running = false;
    precheckState.front.status = 'check_error';
    precheckState.front.canSubmit = false;
    console.warn('Identity precheck request failed:', err);
    if (overall) {
      overall.textContent = 'Check Failed';
      overall.className = 'identity-precheck-overall status-retake_required';
    }
    if (msg) {
      msg.textContent = 'Could not reach pre-check service. Please retry the photo check.';
      msg.className = 'precheck-message status-retake_required';
    }
    setPrecheckNotice(kind, 'check_error', 'Could not reach the ID check service. No attempt was confirmed; retry when the service is available.');
    if (attemptNotice) {
      attemptNotice.textContent = 'The check count could not be confirmed. Retry the photo check when the service is available.';
    }
    precheckState.front.canSubmit = false;
    syncFrontAttemptControls();
    updateSubmitButtonState();
  }
}

function updateIdentityPreview(kind) {
  const input = document.getElementById('identity_' + kind);
  const preview = document.getElementById('identityPreview_' + kind);
  const previewWrap = document.getElementById('identityPreviewWrap_' + kind);
  const slot = document.getElementById('identitySlot_' + kind);
  const badge = document.getElementById('identityBadge_' + kind);
  const retakeBtn = document.querySelector(`#identitySlot_${kind} .identity-retake`);

  if (previewUrls[kind]) URL.revokeObjectURL(previewUrls[kind]);
  const file = (input && input.value && input.files && input.files.length) ? input.files[0] : null;

  if (file && file.type.startsWith('image/')) {
    previewUrls[kind] = URL.createObjectURL(file);
    if (preview) {
      preview.src = previewUrls[kind];
      preview.hidden = false;
    }
    if (previewWrap) previewWrap.hidden = false;
    if (slot) slot.classList.add('slot-complete');
    if (badge) {
      badge.classList.add('badge-ready');
      badge.textContent = 'Ready';
    }
    if (retakeBtn) retakeBtn.hidden = false;
  } else {
    if (preview) {
      preview.removeAttribute('src');
      preview.hidden = true;
    }
    if (previewWrap) previewWrap.hidden = true;
    if (slot) slot.classList.remove('slot-complete');
    if (badge) {
      badge.classList.remove('badge-ready');
      badge.textContent = 'Required';
    }
    if (retakeBtn) retakeBtn.hidden = true;
    if (kind === 'front') resetPrecheckUI('front');
  }
  if (kind === 'front') syncFrontAttemptControls();
  updateSubmitButtonState();
}

function updateIdentityControls(resetFiles = false) {
  const selectedRole = document.querySelector('input.role-choice:checked');
  const worker = !selectedRole || selectedRole.value === 'worker';
  const manual = document.querySelector('input[name=capture_mode]:checked')?.value === 'manual';

  // Update dynamic step numbers
  const stepFront = document.getElementById('identityStep_front');
  const stepSelfie = document.getElementById('identityStep_selfie');
  if (stepFront) stepFront.textContent = '1';
  if (stepSelfie) stepSelfie.textContent = '2';

  // Update mode toggle pills active state
  document.querySelectorAll('.identity-mode-pill').forEach(pill => {
    const radio = pill.querySelector('input[type=radio]');
    pill.classList.toggle('active', !!(radio && radio.checked));
  });

  if (!worker || manual) stopIdentityCamera();

  identityKinds.forEach(kind => {
    const slot = document.getElementById('identitySlot_' + kind);
    const input = document.getElementById('identity_' + kind);
    if (!slot || !input) return;

    if (resetFiles && !(kind === 'front' && frontCheckLocked())) {
      input.value = '';
      updateIdentityPreview(kind);
      if (kind === 'front') resetPrecheckUI('front');
    }
    const manualWrap = slot.querySelector('.identity-manual');
    const cameraBtn = slot.querySelector('.identity-camera-button');
    if (manualWrap) manualWrap.hidden = !manual;
    if (cameraBtn) cameraBtn.hidden = !!manual;

    input.disabled = !worker;
    input.required = worker && !!manual;
  });

  syncFrontAttemptControls();
  updateSubmitButtonState();
  if (resetFiles) {
    setIdentityStatus('Capture method changed. Please provide each required photo again.', 'info');
  }
}

async function openIdentityCamera(kind) {
  if (kind === 'front' && frontCheckLocked()) return;
  stopIdentityCamera();
  const request = identityCameraRequest;
  setIdentityStatus(`Opening camera for ${formatKind(kind)}…`, 'info');
  try {
    if (!navigator.mediaDevices?.getUserMedia) throw new Error('Camera unavailable');
    const stream = await navigator.mediaDevices.getUserMedia({
      video: kind === 'selfie'
        ? { facingMode: 'user' }
        : { facingMode: 'environment', width: { ideal: 1600 }, height: { ideal: 1200 } },
      audio: false
    });
    if (request !== identityCameraRequest || document.hidden) {
      stream.getTracks().forEach(track => track.stop());
      return;
    }
    identityStream = stream;
    identityActiveKind = kind;
    if (identityVideo) {
      identityVideo.srcObject = identityStream;
      await identityVideo.play();
    }
    if (identityCamera) identityCamera.hidden = false;
    setIdentityStatus(`Camera ready for ${formatKind(kind)}. Hold steady and capture.`, 'info');
    const captureBtn = document.getElementById('capturePhoto');
    if (captureBtn) captureBtn.focus();
  } catch (error) {
    stopIdentityCamera();
    setIdentityStatus('Camera unavailable. Switch to "Upload Files" to choose your photos.', 'warning');
  }
}

document.querySelectorAll('.identity-camera-button').forEach(button => {
  button.addEventListener('click', () => {
    if (button.dataset.kind === 'front' && frontCheckLocked()) return;
    identityOpener = button;
    openIdentityCamera(button.dataset.kind);
  });
});

const stopCameraBtn = document.getElementById('stopCamera');
if (stopCameraBtn) {
  stopCameraBtn.addEventListener('click', () => {
    stopIdentityCamera();
    setIdentityStatus('');
    identityOpener?.focus();
  });
}

const capturePhotoBtn = document.getElementById('capturePhoto');
if (capturePhotoBtn) {
  capturePhotoBtn.addEventListener('click', () => {
    if (!identityStream || !identityActiveKind || !identityVideo || !identityVideo.videoWidth) return;
    const kind = identityActiveKind;
    const canvas = document.createElement('canvas');
    canvas.width = identityVideo.videoWidth;
    canvas.height = identityVideo.videoHeight;
    canvas.getContext('2d').drawImage(identityVideo, 0, 0);
    canvas.toBlob(blob => {
      if (!blob) {
        setIdentityStatus('Could not capture the image. Please try again.', 'warning');
        return;
      }
      const file = new File([blob], `identity-${kind}.jpg`, { type: 'image/jpeg' });
      if (kind === 'front' && frontCheckLocked()) {
        stopIdentityCamera();
        return;
      }
      const files = new DataTransfer();
      files.items.add(file);
      const input = document.getElementById('identity_' + kind);
      if (input) {
        input.files = files.files;
        updateIdentityPreview(kind);
      }
      stopIdentityCamera();
      const dimensions = `${canvas.width}×${canvas.height}`;
      setIdentityStatus(`${formatKind(kind)} captured at ${dimensions}. Review your photo or retake if needed.`, 'success');
      const retakeBtn = document.querySelector(`#identitySlot_${kind} .identity-retake`);
      if (retakeBtn) retakeBtn.focus();

      if (kind === 'front') {
        runIdentityPrecheck('front', file);
      }
    }, 'image/jpeg', 0.85);
  });
}

identityKinds.forEach(kind => {
  const input = document.getElementById('identity_' + kind);
  if (input) {
    input.addEventListener('change', () => {
      if (kind === 'front' && frontCheckLocked()) {
        restoreLockedFrontFile();
        setIdentityStatus('OCR retries are locked after escalation. Submit the checked ID and your selfie for administrator review.', 'warning');
        return;
      }
      updateIdentityPreview(kind);
      if (input.files && input.files.length) {
        setIdentityStatus(`${formatKind(kind)} file selected.`, 'success');
        if (kind === 'front') {
          runIdentityPrecheck('front', input.files[0]);
        }
      } else {
        if (kind === 'front') resetPrecheckUI('front');
      }
      updateSubmitButtonState();
    });
  }
});

document.addEventListener('click', event => {
  const retakeBtn = event.target.closest('.identity-retake');
  if (!retakeBtn) return;
  const kind = retakeBtn.dataset.kind || (retakeBtn.closest('.identity-slot')?.id?.replace('identitySlot_', ''));
  if (!kind) return;
  if (kind === 'front' && frontCheckLocked()) return;
  const input = document.getElementById('identity_' + kind);
  if (input) {
    input.value = '';
    try {
      const dt = new DataTransfer();
      input.files = dt.files;
    } catch(e) {}
  }
  updateIdentityPreview(kind);
  if (kind === 'front') resetPrecheckUI('front');
  updateSubmitButtonState();
  setIdentityStatus('');
  const isManual = document.querySelector('input[name=capture_mode]:checked')?.value === 'manual';
  if (isManual && input) {
    input.focus();
  } else {
    openIdentityCamera(kind);
  }
});

if (identityType) {
  identityType.addEventListener('change', () => {
    if (frontCheckLocked()) {
      identityType.value = precheckState.front.documentType;
      setIdentityStatus('The ID type used for the completed checks is locked for administrator review.', 'warning');
      return;
    }
    stopIdentityCamera();
    updateIdentityControls();
    const frontInput = document.getElementById('identity_front');
    const frontFile = (frontInput && frontInput.files && frontInput.files[0]) ? frontInput.files[0] : precheckState.front.file;
    if (frontFile && identityType.value) {
      runIdentityPrecheck('front', frontFile);
    } else {
      resetPrecheckUI('front');
    }
  });
}

identityModes.forEach(mode => {
  mode.addEventListener('change', () => {
    updateIdentityControls(true);
  });
});

document.addEventListener('visibilitychange', () => {
  if (document.hidden) stopIdentityCamera();
});

window.addEventListener('pagehide', () => {
  stopIdentityCamera();
  Object.values(previewUrls).forEach(url => URL.revokeObjectURL(url));
});

if (identityForm) {
  identityForm.addEventListener('submit', event => {
    const roleChoice = document.querySelector('input.role-choice:checked');
    if (roleChoice && roleChoice.value === 'customer') return;

    const currentRegName = ((document.getElementById('first_name')?.value || '') + ' ' + (document.getElementById('last_name')?.value || '')).trim().toLowerCase();
    if (precheckState.front.checkedName && currentRegName !== precheckState.front.checkedName) {
      event.preventDefault();
      precheckState.front.canSubmit = false;
      updateSubmitButtonState();
      setIdentityStatus('Your registered name was modified after ID verification. Please re-verify your ID photo.', 'warning');
      const frontInput = document.getElementById('identity_front');
      const frontFile = (frontInput && frontInput.files && frontInput.files[0]) ? frontInput.files[0] : precheckState.front.file;
      if (frontFile) runIdentityPrecheck('front', frontFile);
      return;
    }

    const frontInput = document.getElementById('identity_front');
    const selfieInput = document.getElementById('identity_selfie');
    if (!frontInput?.files?.length) {
      event.preventDefault();
      setIdentityStatus('Capture or upload your ID front before submitting.', 'warning');
      return;
    }

    if (precheckState.front.running) {
      event.preventDefault();
      setIdentityStatus('Please wait for the automated ID check to finish before submitting.', 'warning');
      return;
    }

    if (precheckState.front.canSubmit !== true) {
      event.preventDefault();
      setIdentityStatus('Please address the ID pre-check issues before submitting.', 'warning');
      const wrap = document.getElementById('identityPrecheckWrap_front');
      if (wrap) wrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      return;
    }

    if (!selfieInput?.files?.length) {
      event.preventDefault();
      setIdentityStatus('Capture or upload your selfie before submitting.', 'warning');
      const isManual = document.querySelector('input[name=capture_mode]:checked')?.value === 'manual';
      const targetFocus = document.querySelector(`#identitySlot_selfie ${isManual ? 'input[type=file]' : '.identity-camera-button'}`);
      if (targetFocus) targetFocus.focus();
    }
  });
}

const fNameInput = document.getElementById('first_name');
const lNameInput = document.getElementById('last_name');

function getCurrentRegName() {
  return ((fNameInput?.value || '') + ' ' + (lNameInput?.value || '')).trim().toLowerCase();
}

function onRegistrationNameInput() {
  if (frontCheckLocked()) {
    const firstName = document.getElementById('first_name');
    const lastName = document.getElementById('last_name');
    if (firstName) firstName.value = precheckState.front.firstName;
    if (lastName) lastName.value = precheckState.front.lastName;
    return;
  }
  const currentName = getCurrentRegName();
  if (precheckState.front.checkedName && currentName !== precheckState.front.checkedName) {
    if (precheckState.front.canSubmit) {
      precheckState.front.canSubmit = false;
      updateSubmitButtonState();
      const valName = document.getElementById('precheckVal_name_front');
      if (valName && precheckState.front.file) {
        valName.textContent = 'Name edited (re-check required)';
        valName.className = 'identity-precheck-badge badge-warning';
      }
      const overall = document.getElementById('precheckOverall_front');
      if (overall && precheckState.front.file) {
        overall.textContent = 'Action Required';
        overall.className = 'identity-precheck-overall status-action';
      }
    }
  }
}

function onRegistrationNameChange() {
  const frontInput = document.getElementById('identity_front');
  const frontFile = (frontInput && frontInput.files && frontInput.files[0]) ? frontInput.files[0] : precheckState.front.file;
  if (frontFile && identityType && identityType.value) {
    runIdentityPrecheck('front', frontFile);
  }
}

if (fNameInput) {
  fNameInput.addEventListener('input', onRegistrationNameInput);
  fNameInput.addEventListener('change', onRegistrationNameChange);
}
if (lNameInput) {
  lNameInput.addEventListener('input', onRegistrationNameInput);
  lNameInput.addEventListener('change', onRegistrationNameChange);
}

window.addEventListener('DOMContentLoaded', () => updateIdentityControls());
