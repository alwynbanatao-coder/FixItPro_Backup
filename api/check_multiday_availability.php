<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/classes/SpecificServiceDiscovery.php';
require_once __DIR__ . '/../includes/classes/WorkerSpecificServiceManagement.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['available' => false, 'error' => 'Use POST to check a multi-day schedule.']);
    exit;
}

requireLogin(ROLE_CUSTOMER);

try {
    $workerId = filter_var($_POST['worker_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$workerId) {
        throw new DomainException('Choose a valid worker.');
    }

    $rawSessions = $_POST['sessions'] ?? null;
    if (is_string($rawSessions)) {
        if (strlen($rawSessions) > 32768) {
            throw new DomainException('Provide 2 to 7 valid work dates.');
        }
        $decoded = json_decode($rawSessions, true);
        if (!is_array($decoded)) {
            throw new DomainException('Provide 2 to 7 valid work dates.');
        }
        $rawSessions = $decoded;
    }
    if (!is_array($rawSessions)) {
        throw new DomainException('Provide 2 to 7 valid work dates.');
    }

    $rawServices = $_POST['services'] ?? null;
    if (is_array($rawServices)) {
        $rawServices = implode(',', array_map('strval', $rawServices));
    }
    $serviceIds = SpecificServiceDiscovery::ids($rawServices);
    $pdo = getDB();
    $profileQuery = $pdo->prepare("SELECT wp.id FROM worker_profiles wp
        JOIN users u ON u.id=wp.user_id
        WHERE u.id=? AND u.role='worker' AND u.is_active=1 AND u.is_verified=1
          AND u.email_verified_at IS NOT NULL");
    $profileQuery->execute([$workerId]);
    $profileId = (int)$profileQuery->fetchColumn();
    if ($profileId < 1) {
        throw new DomainException('The selected worker is unavailable.');
    }

    $sessions = AppointmentValidator::normalizeMultiDaySessions($rawSessions);
    $manager = new WorkerSpecificServiceManagement($pdo);
    $eligibilityConflicts = [];
    foreach ($sessions as $session) {
        foreach ($serviceIds as $serviceId) {
            $eligibility = $manager->eligibility($profileId, $serviceId, true, $session['work_date']);
            if (!$eligibility['eligible']) {
                $eligibilityConflicts[] = [
                    'session_number' => $session['session_number'],
                    'work_date' => $session['work_date'],
                    'reason' => $eligibility['reason'],
                ];
            }
        }
    }

    $validation = (new AppointmentValidator($pdo))->validateMultiDaySessions($workerId, $sessions);
    $conflicts = array_merge($validation['conflicts'], $eligibilityConflicts);
    $available = $conflicts === [];
    $error = $conflicts[0]['reason'] ?? '';
    http_response_code($available ? 200 : 409);
    echo json_encode([
        'available' => $available,
        'error' => $error,
        'total_days' => $validation['total_days'],
        'total_minutes' => $validation['total_minutes'],
        'total_hours' => $validation['total_hours'],
        'sessions' => $validation['sessions'],
        'conflicts' => $conflicts,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (DomainException | InvalidArgumentException $e) {
    http_response_code($e instanceof DomainException && $e->getCode() === 403 ? 403 : 422);
    echo json_encode([
        'available' => false,
        'error' => $e->getMessage(),
        'total_days' => 0,
        'total_minutes' => 0,
        'total_hours' => 0,
        'sessions' => [],
        'conflicts' => [],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('Multi-day availability check failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'available' => false,
        'error' => 'Availability could not be checked. Try again shortly.',
        'total_days' => 0,
        'total_minutes' => 0,
        'total_hours' => 0,
        'sessions' => [],
        'conflicts' => [],
    ], JSON_UNESCAPED_UNICODE);
}
