<?php
/**
 * FixItPro — Customer Booking Page Helpers
 * Extracted from customer/book.php to keep the page controller thin.
 * Handles: visitor preservation, confirmed state, booking submission,
 * pre-selected worker/category lookup, and address prefill.
 */

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/classes/BookingService.php';
require_once __DIR__ . '/../../includes/booking_errors.php';
require_once __DIR__ . '/../../includes/customer_profile.php';

$bacolod_barangays = customerProfileBarangays();

// ── 1. Visitor Preservation Check ────────────────────────────────
// If unauthenticated, preserve the selected worker/category and redirect to login/register
if (!isLoggedIn()) {
    $intent = rememberBookingIntent($_SESSION, $_GET);
    $_SESSION['redirect_after_login'] = bookingIntentTarget($intent, BASE_URL, !empty($intent['services']));
    redirect('/login.php');
}

requireLogin(ROLE_CUSTOMER);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_booking') {
    verifyCsrf();
    http_response_code(410);
    header('Content-Type: text/html; charset=UTF-8');
    $discoveryUrl = htmlspecialchars(BASE_URL . '/customer/discover.php', ENT_QUOTES, 'UTF-8');
    exit('<!doctype html><html lang="en"><meta charset="utf-8"><title>Booking flow retired</title><body><h1>Hourly booking is no longer available</h1><p>Use specific-service discovery to request a quotation.</p><p><a href="' . $discoveryUrl . '">Go to specific-service discovery</a></p></body></html>');
}

currentBookingIntent($_SESSION);
$user = getCurrentUser();
$pdo  = getDB();
$specificCutover = BookingPricing::specificQuoteEnabled($pdo);
$legacyCutoverBlocked = false;
if ($specificCutover && !(isset($_GET['confirmed']) && $_GET['confirmed'] === '1')) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verifyCsrf();
        http_response_code(403);
        $legacyCutoverBlocked = true;
        $error = 'Legacy category-only hourly booking creation is disabled. Use specific-service discovery and quotation requests.';
        $bookingDraft = [];
        $confirmedBooking = null;
        $categories = [];
        $preselectedWorker = null;
        $profileStorageReady = false;
        $profileComplete = false;
        return;
    }
    $handoffParams = [];
    if (isset($_GET['worker_id']) && is_string($_GET['worker_id']) && ctype_digit($_GET['worker_id']) && (int)$_GET['worker_id'] > 0) {
        $handoffParams['worker_id'] = (int)$_GET['worker_id'];
    }
    $catParam = $_GET['category'] ?? ($_GET['category_id'] ?? null);
    if (is_string($catParam) && ctype_digit($catParam) && (int)$catParam > 0) {
        $handoffParams['category'] = (int)$catParam;
    }
    if (isset($_GET['services']) && is_string($_GET['services']) && preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D', $_GET['services'])) {
        $handoffParams['services'] = $_GET['services'];
    }
    redirect('/customer/discover.php' . ($handoffParams ? '?' . http_build_query($handoffParams) : ''));
}
$customerProfile = loadCustomerProfileAddress($pdo, (int)$user['id']);
$profileStorageReady = !empty($customerProfile['storage_ready']);
$profileComplete = !empty($customerProfile['complete']);

$categories  = $pdo->query('SELECT * FROM categories WHERE is_active=1')->fetchAll();
$validCategoryIds = array_map(static fn($category) => (int)$category['id'], $categories);
$error = '';
$bookingErrorField = '';
$bookingOutcomeUnknown = false;
$bookingDraft = [];

if (!$user['email_verified_at']) {
    $error = 'Please verify your email before booking a service.';
}

// ── 2. Handle Confirmed State Display ────────────────────────────
$confirmedBookingId = (int)($_GET['booking_id'] ?? 0);
$confirmedBooking   = null;
if ($confirmedBookingId > 0 && isset($_GET['confirmed']) && $_GET['confirmed'] === '1') {
    $confStmt = $pdo->prepare("
        SELECT b.*, 
               w.name AS worker_name, w.avatar AS worker_avatar, w.phone AS worker_phone, w.is_verified AS worker_is_verified,
               b.hourly_rate_snapshot AS hourly_rate,
               COALESCE((SELECT ROUND(AVG(r.rating), 2) FROM reviews r WHERE r.worker_id = w.id AND r.is_hidden = 0), wp.avg_rating, 0.00) AS avg_rating,
               (SELECT COUNT(*) FROM bookings b2 WHERE b2.worker_id = w.id AND b2.status = 'completed') AS total_jobs,
               c.name AS category_name
        FROM bookings b
        JOIN users w ON w.id = b.worker_id
        LEFT JOIN worker_profiles wp ON wp.user_id = w.id
        LEFT JOIN categories c ON c.id = b.category_id
        WHERE b.id = ? AND b.customer_id = ?
    ");
    $confStmt->execute([$confirmedBookingId, $user['id']]);
    $confirmedBooking = $confStmt->fetch();
    if ($confirmedBooking) {
        if (($confirmedBooking['booking_model'] ?? 'legacy_hourly') === 'specific_quote' && $specificCutover) {
            redirect('/quotation_requests.php?id=' . (int)$confirmedBooking['id']);
        }
        $av = $confirmedBooking['worker_avatar'] ?? '';
        if ($av) {
            if (str_starts_with($av, 'http://') || str_starts_with($av, 'https://')) {
                $confirmedBooking['avatar_url'] = $av;
            } elseif (str_starts_with($av, 'assets/')) {
                $confirmedBooking['avatar_url'] = BASE_URL . '/' . $av;
            } else {
                $confirmedBooking['avatar_url'] = BASE_URL . '/assets/uploads/avatars/' . $av;
            }
        } else {
            $confirmedBooking['avatar_url'] = null;
        }
    }
}

// ── 3. Handle Final Booking Submission ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'confirm_booking') {
    verifyCsrf();
    $bookingDraft = array_filter($_POST, 'is_string');

    $invalidField = false;
    foreach (['idempotency_token', 'cancellation_policy_version', 'cancellation_policy_agreed', 'worker_id', 'category_id', 'scheduled_at', 'description',
              'street', 'barangay', 'address', 'lat', 'lng',
              'destination_confirmed', 'booking_address_confirmed', 'is_advance_booking', 'duration_hours'] as $field) {
        if (isset($_POST[$field]) && !is_string($_POST[$field])) {
            $invalidField = true;
            break;
        }
    }

    if ($invalidField) {
        http_response_code(400);
        $error = 'The booking request contains an invalid field. Review the form and try again.';
    } elseif (!$user['email_verified_at']) {
        $error = 'Please verify your email before booking a service.';
    } elseif ($profileStorageReady && !$profileComplete) {
        $error = 'Complete your My Profile address, Bacolod barangay, and confirmed map pin before submitting a booking.';
        $bookingErrorField = 'profile';
    } else {
        $submittedIdempotencyToken = trim($_POST['idempotency_token'] ?? '');
        $workerId    = (int)($_POST['worker_id'] ?? 0);
        $catId       = (int)($_POST['category_id'] ?? 0);
        $scheduled   = trim($_POST['scheduled_at'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $street      = trim($_POST['street'] ?? '');
        $barangay    = trim($_POST['barangay'] ?? '');
        $house       = trim($_POST['address'] ?? '');
        $rawLat = $_POST['lat'] ?? null;
        $rawLng = $_POST['lng'] ?? null;
        $addressOnly = ($rawLat === null || $rawLat === '') && ($rawLng === null || $rawLng === '');
        $coordinateError = !$addressOnly && !serviceCoordinatesValid($rawLat, $rawLng);
        $lat = $addressOnly || $coordinateError ? null : (float)$rawLat;
        $lng = $addressOnly || $coordinateError ? null : (float)$rawLng;
        // Address-only locations stay uncertain; never invent an exact destination.
        $destinationConfirmed = !$addressOnly && !$coordinateError && ($_POST['destination_confirmed'] ?? '') === '1';
        $photoFile   = $_FILES['job_photo'] ?? null;
        $isAdvance   = !empty($_POST['is_advance_booking']) ? true : false;

        $combinedAddress = trim(implode(', ', array_filter([
            $house,
            $street,
            $barangay,
            'Bacolod City', 'Negros Occidental', 'Philippines'
        ], fn($value) => $value !== '')));

        $pinDistanceError = null;
        if ($lat !== null && $lng !== null && in_array($barangay, $bacolod_barangays, true)) {
            $centroids = function_exists('getBacolodBarangayCoordinates') ? getBacolodBarangayCoordinates() : [];
            if (isset($centroids[$barangay])) {
                [$cLat, $cLng] = $centroids[$barangay];
                $distKm = bacolodDistanceKm((float)$lat, (float)$lng, (float)$cLat, (float)$cLng);
                $isExpansive = in_array($barangay, [
                    'Alangilan', 'Granada', 'Cabug', 'Felisa', 'Handumanan',
                    'Mansilingan', 'Punta Taytay', 'Vista Alegre', 'Sum-ag', 'Pahanocoy', 'Tangub'
                ], true);
                $maxRadius = $isExpansive ? 6.5 : 3.5;
                if ($distKm > $maxRadius) {
                    $roundedDist = round($distKm, 1);
                    $pinDistanceError = "The pinned location is {$roundedDist} km away from {$barangay}'s center. Please place your pin within {$barangay} or select the matching barangay.";
                }
            }
        }

        $addressQualityErr = validateBookingAddressQuality($street !== '' ? $street : $house);

        if ($submittedIdempotencyToken !== '' && !preg_match('/\A[0-9a-f]{32}\z/', $submittedIdempotencyToken)) {
          http_response_code(400);
          $error = 'This booking form is invalid. Open a new booking form and try again.';
        } elseif ($addressQualityErr !== null) {
          $error = $addressQualityErr;
          $bookingErrorField = 'inputStreet';
        } elseif ($addressOnly || $coordinateError || $lat === null || $lng === null || !isWithinBacolodBoundary($lat, $lng)) {
          $error = 'A confirmed map pin within Bacolod City is required for your booking address to ensure accurate dispatch and worker safety.';
          $bookingErrorField = 'destination';
        } elseif (!$destinationConfirmed) {
          $error = 'Please confirm that the map pin is the exact service destination.';
          $bookingErrorField = 'destination';
        } elseif ($coordinateError) {
          $error = 'The map pin is invalid. Set it again on the map, or continue with just your street and barangay.';
          $bookingErrorField = 'destination';
        } elseif (!in_array($barangay, $bacolod_barangays, true)) {
          $error = 'Choose a valid Bacolod City barangay for the service address.';
          $bookingErrorField = 'inputBarangay';
        } elseif ($pinDistanceError !== null) {
          $error = $pinDistanceError;
          $bookingErrorField = 'inputBarangay';
        } elseif (($descWordCount = BookingService::countWords($description)) < BookingService::MIN_DESCRIPTION_WORDS) {
          $needed = BookingService::MIN_DESCRIPTION_WORDS - $descWordCount;
          $error = $descWordCount === 0
            ? 'Please provide a detailed job description of at least ' . BookingService::MIN_DESCRIPTION_WORDS . ' words.'
            : "Please add at least {$needed} more word" . ($needed === 1 ? '' : 's') . " to your job description (minimum " . BookingService::MIN_DESCRIPTION_WORDS . " words).";
          $bookingErrorField = 'inputJobDescription';
        } elseif (!$workerId || !$catId || !$scheduled || !$combinedAddress) {
          $error = 'Please provide a detailed description of the work, service address, schedule slot, worker, and service.';
          $bookingErrorField = 'filterBookingSlot';
        } else {
            $bookingService = new BookingService($pdo, (int)$user['id'], ROLE_CUSTOMER);
            try {
                $requestKey = $submittedIdempotencyToken === '' ? null : $submittedIdempotencyToken;
                $fingerprint = null;
                if ($requestKey !== null) {
                    $photoHash = $photoFile !== null && ($photoFile['error'] ?? null) !== UPLOAD_ERR_NO_FILE
                        ? inspectSecureUpload($photoFile, ['image/jpeg', 'image/png', 'image/webp'])['hash']
                        : null;
                    $details = [
                        $workerId, $catId, $scheduled, $description, $combinedAddress,
                        $lat, $lng, $destinationConfirmed, $_POST['duration_hours'] ?? null, $photoHash,
                    ];
                    if (isset($_POST['cancellation_policy_version'])) {
                        $details[] = [$_POST['cancellation_policy_version'], $_POST['cancellation_policy_agreed'] ?? null];
                    }
                    $fingerprint = hash('sha256', json_encode($details, JSON_THROW_ON_ERROR));
                }
                $create = static fn() => $bookingService->createBooking(
                    (int)$user['id'],
                    $workerId,
                    $catId,
                    $scheduled,
                    $description,
                    $combinedAddress,
                    $lat,
                    $lng,
                    $photoFile,
                    $isAdvance,
                    $_POST['duration_hours'] ?? null,
                    $destinationConfirmed,
                    $requestKey,
                    $fingerprint,
                    $_POST
                );
                $created = $requestKey === null
                    ? $create()
                    : $bookingService->createBookingOnce((int)$user['id'], $requestKey, $fingerprint, $create);

                // Clear visitor pending booking session
                unset($_SESSION['pending_booking']);

                if (!empty($created['replayed'])) {
                    redirect('/customer/book.php?confirmed=1&booking_id=' . $created['booking_id']);
                }

                if (!empty($created['is_advance_booking'])) {
                    flash('success', 'Advance booking request sent. Check Booking History for the worker’s response.');
                } else {
                    flash('success', 'Booking submitted successfully! Waiting for the worker to confirm.');
                }
                redirect('/customer/book.php?confirmed=1&booking_id=' . $created['booking_id']);
            } catch (Throwable $e) {
                if ($e instanceof DomainException && $e->getCode() === 409) {
                    http_response_code(409);
                }
                $response = bookingErrorResponse($e, 'create');
                $error = $response['message'];
                $bookingOutcomeUnknown = !$response['expected']
                    || in_array($error, [
                        'This booking request is still processing. Please retry shortly.',
                        'This booking form was already submitted with different details. Open a new booking form and try again.',
                    ], true);
                if ($bookingOutcomeUnknown) {
                    $error = 'We could not confirm the outcome of this request. Check Booking History for this worker and appointment before starting another request.';
                } else {
                    $bookingErrorField = match (true) {
                        in_array($error, [BookingCancellation::AGREEMENT_REQUIRED, BookingCancellation::POLICY_CHANGED], true) => 'cancellationPolicyAgreement',
                        str_contains($error, 'file') || str_contains($error, 'upload') || str_contains($error, 'image') => 'jobPhotoDropzone',
                        str_contains($error, 'location') || str_contains($error, 'coordinates') => 'destination',
                        str_contains($error, 'address') => 'inputStreet',
                        str_contains($error, 'duration') => 'estimatedDurationSelect',
                        str_contains($error, 'service category') || str_contains($error, 'selected service') => 'filterCategory',
                        str_contains($error, 'appointment') || str_contains($error, 'scheduled') || str_contains($error, 'working hours')
                            || str_contains($error, 'offline') || str_contains($error, 'unavailable') => 'filterBookingSlot',
                        default => '',
                    };
                }
            }
        }
    }
}

$cancellationPolicy = null;
$cancellationPolicyUnavailable = false;
try {
    $cancellationPolicy = BookingCancellation::enrollment($pdo);
} catch (Throwable $exception) {
    $cancellationPolicyUnavailable = true;
    $error = bookingErrorResponse($exception, 'create')['message'];
}

// ── 3b. Check for Pre-selected Worker or Category ────────────────
$preWorkerId = (int)($bookingDraft['worker_id'] ?? $_GET['worker_id'] ?? $_SESSION['pending_booking']['worker_id'] ?? 0);
$preCatId    = (int)($bookingDraft['category_id'] ?? $_GET['category'] ?? $_GET['category_id'] ?? $_SESSION['pending_booking']['category_id'] ?? 0);
if (!in_array($preCatId, $validCategoryIds, true)) {
  $preCatId = 0;
}

$preselectedWorker = null;
if ($preWorkerId > 0) {
    $pwStmt = $pdo->prepare("
         SELECT u.id, wp.id AS worker_profile_id, u.name, u.avatar, u.is_verified, u.email_verified_at,
                (SELECT MIN(ws.hourly_rate) FROM worker_services ws JOIN categories c ON c.id=ws.category_id AND c.is_active=1 WHERE ws.worker_id=wp.id AND ws.status='eligible') AS hourly_rate, wp.minimum_billable_hours,
                COALESCE((SELECT ROUND(AVG(r.rating), 2) FROM reviews r WHERE r.worker_id = u.id AND r.is_hidden = 0), wp.avg_rating, 0.00) AS avg_rating,
                (SELECT COUNT(*) FROM bookings b2 WHERE b2.worker_id = u.id AND b2.status = 'completed') AS total_jobs,
                wp.bio, wp.experience_years, wp.is_available, wp.accepts_advance_booking, wp.service_lat, wp.service_lng,
           EXISTS(SELECT 1 FROM bookings b WHERE b.worker_id=u.id AND b.status IN ('arrived','in_progress')) AS is_busy,
               (SELECT COUNT(*) FROM reviews WHERE worker_id=u.id AND is_hidden=0) AS review_count,
               (SELECT GROUP_CONCAT(c.name SEPARATOR ', ') FROM worker_services ws JOIN categories c ON c.id=ws.category_id WHERE ws.worker_id=wp.id AND c.is_active=1 AND ws.status='eligible') AS services_names,
               (SELECT GROUP_CONCAT(c.id) FROM worker_services ws JOIN categories c ON c.id=ws.category_id AND c.is_active=1 WHERE ws.worker_id=wp.id AND ws.status='eligible') AS services_ids,
               (SELECT MIN(c.id) FROM worker_services ws JOIN categories c ON c.id=ws.category_id AND c.is_active=1 WHERE ws.worker_id=wp.id AND ws.status='eligible') AS default_cat_id
        FROM users u
        JOIN worker_profiles wp ON wp.user_id = u.id
        WHERE u.id = ? AND u.role = 'worker' AND u.is_active = 1 AND u.is_verified = 1 AND u.email_verified_at IS NOT NULL
    ");
    $pwStmt->execute([$preWorkerId]);
    $preselectedWorker = $pwStmt->fetch();
    if ($preselectedWorker && empty($preselectedWorker['services_ids'])) {
      $preselectedWorker = null;
    }
    if ($preselectedWorker && !AppointmentValidator::isBookableByAvailability(
        (bool)$preselectedWorker['is_available'],
        $preselectedWorker['accepts_advance_booking'] !== null
            ? (bool)$preselectedWorker['accepts_advance_booking']
            : null
    )) {
      $preselectedWorker = null;
    }
    if ($preselectedWorker) {
      $workerIsOnline = (bool)$preselectedWorker['is_available'];
      $workerIsBusy = (bool)$preselectedWorker['is_busy'];
      $workerAcceptsAdvance = (bool)($preselectedWorker['accepts_advance_booking'] ?? 1);
      $preselectedWorker['status_label'] = $workerIsBusy
        ? 'Busy — Book for Another Date'
        : ($workerIsOnline ? 'Online — Choose an Appointment' : ($workerAcceptsAdvance ? 'Offline — Advance Booking' : 'Unavailable — Not Accepting Bookings'));
      $hasSavedLocation = $preselectedWorker['service_lat'] !== null && $preselectedWorker['service_lng'] !== null
        && isWithinBacolodBoundary((float)$preselectedWorker['service_lat'], (float)$preselectedWorker['service_lng']);
      $preselectedWorker['lat'] = $hasSavedLocation ? (float)$preselectedWorker['service_lat'] : null;
      $preselectedWorker['lng'] = $hasSavedLocation ? (float)$preselectedWorker['service_lng'] : null;
      $preselectedWorker['location_type'] = $hasSavedLocation ? 'saved' : 'unset';
        $av = $preselectedWorker['avatar'] ?? '';
        if ($av) {
            if (str_starts_with($av, 'http://') || str_starts_with($av, 'https://')) {
                $preselectedWorker['avatar_url'] = $av;
            } elseif (str_starts_with($av, 'assets/')) {
                $preselectedWorker['avatar_url'] = BASE_URL . '/' . $av;
            } else {
                $preselectedWorker['avatar_url'] = BASE_URL . '/assets/uploads/avatars/' . $av;
            }
        } else {
            $preselectedWorker['avatar_url'] = null;
        }
    }

  if ($preWorkerId > 0 && !$preselectedWorker) {
    $error = 'That worker is no longer eligible for booking. Please select another verified worker.';
    $preWorkerId = 0;
  }
  if ($preselectedWorker) {
    // If no service category was specified in the URL but the worker only offers one service, automatically select it
    if ($preCatId === 0 && !empty($preselectedWorker['default_cat_id']) && !str_contains($preselectedWorker['services_ids'] ?? '', ',')) {
      $preCatId = (int)$preselectedWorker['default_cat_id'];
    }

    if ($preCatId > 0) {
      $selectedServiceStmt = $pdo->prepare("SELECT ws.hourly_rate FROM worker_services ws JOIN categories c ON c.id=ws.category_id AND c.is_active=1 WHERE ws.worker_id = ? AND ws.category_id = ? AND ws.status='eligible' LIMIT 1");
      $selectedServiceStmt->execute([(int)$preselectedWorker['worker_profile_id'], $preCatId]);
      $selectedRate = $selectedServiceStmt->fetchColumn();
      if ($selectedRate === false) {
        $error = 'This worker does not offer the selected service. Choose another worker who offers it, or change the service.';
        $preselectedWorker = null;
        $preWorkerId = 0;
      } else {
        $preselectedWorker['hourly_rate'] = (float)$selectedRate;
      }
    }
  }
}

// ── Address Prefill from Customer Profile ────────────────────────
$userSavedAddress = trim($user['address'] ?? '');
$prefillBarangay  = '';
$prefillStreet    = '';
$prefillHouse     = '';
$prefillLat = null;
$prefillLng = null;

if ($profileStorageReady) {
    $prefillBarangay = in_array($customerProfile['default_barangay'] ?? '', $bacolod_barangays, true)
        ? $customerProfile['default_barangay'] : '';
    $prefillStreet = (string)($customerProfile['address'] ?? '');
    $prefillHouse = customerProfileAddressParts($customerProfile)['house'];
    if (serviceCoordinatesValid($customerProfile['default_lat'] ?? null, $customerProfile['default_lng'] ?? null)
        && isWithinBacolodBoundary($customerProfile['default_lat'], $customerProfile['default_lng'])) {
        $prefillLat = (string)$customerProfile['default_lat'];
        $prefillLng = (string)$customerProfile['default_lng'];
    }
} elseif ($userSavedAddress !== '') {
    foreach ($bacolod_barangays as $brgy) {
        if (stripos($userSavedAddress, $brgy) !== false) {
            $prefillBarangay = $brgy;
            break;
        }
    }
    $cleanStreet = $userSavedAddress;
    if ($prefillBarangay !== '') {
        $cleanStreet = preg_replace('/\b' . preg_quote($prefillBarangay, '/') . '\b/i', '', $cleanStreet);
    }
    $cleanStreet = preg_replace('/\b(bacolod(\s+city)?|negros(\s+occidental)?|philippines)\b/i', '', $cleanStreet);
    $cleanStreet = trim(preg_replace('/[,\s]+/', ' ', $cleanStreet), " ,-");
    $prefillStreet = $cleanStreet;
}

if ($bookingDraft) {
    $prefillStreet = $bookingDraft['street'] ?? '';
    $prefillBarangay = in_array($bookingDraft['barangay'] ?? '', $bacolod_barangays, true) ? $bookingDraft['barangay'] : '';
    $prefillHouse = $bookingDraft['address'] ?? '';
    if (serviceCoordinatesValid($bookingDraft['lat'] ?? null, $bookingDraft['lng'] ?? null)
        && isWithinBacolodBoundary($bookingDraft['lat'], $bookingDraft['lng'])) {
        $prefillLat = (string)$bookingDraft['lat'];
        $prefillLng = (string)$bookingDraft['lng'];
    } else {
        $prefillLat = $prefillLng = null;
    }
}
$hasSavedCustomerAddress = $profileStorageReady && $profileComplete;

$pageTitle = 'Book a Service';
