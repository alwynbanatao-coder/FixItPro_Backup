<?php
/**
 * FixItPro — Authenticated Document & Media Viewer
 * GET /api/serve_document.php?type=verification|certification|proof|portfolio&id=X
 */
require_once __DIR__ . '/../includes/auth.php';

// Approved work samples remain public; every other document requires an active account.
if (($_GET['type'] ?? '') !== 'portfolio' || isLoggedIn()) {
    requireLogin();
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$userRole = $_SESSION['user_role'] ?? '';
$pdo = getDB();

$type = $_GET['type'] ?? '';
$id   = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]]);
if (!is_string($type) || $id === false) {
    http_response_code(400);
    die('Invalid document request parameters.');
}

$filePath = null;
$mimeType = null;
$downloadName = null;

if ($type === 'verification' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT v.file_path, v.document_type, v.evidence_kind, wp.user_id AS worker_user_id
        FROM worker_verifications v
        JOIN worker_profiles wp ON wp.id = v.worker_id
        WHERE v.id = ?
    ');
    $stmt->execute([$id]);
    $doc = $stmt->fetch();

    if (!$doc) {
        http_response_code(404);
        die('Verification document not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$doc['worker_user_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $doc['file_path'];
    $evidenceSuffix = !empty($doc['evidence_kind']) ? '_' . preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string)$doc['evidence_kind']) : '';
    $downloadName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $doc['document_type']) . $evidenceSuffix;
} elseif ($type === 'identity_attempt' && $id > 0) {
    if ($userRole !== ROLE_ADMIN) {
        http_response_code(403);
        die('Access denied.');
    }
    $attemptNumber = filter_var($_GET['attempt'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>3]]);
    if ($attemptNumber === false) {
        http_response_code(400);
        die('Invalid identity attempt request.');
    }
    $stmt = $pdo->prepare('
        SELECT p.attempt_logs_json
        FROM worker_verifications parent
        JOIN worker_identity_prechecks p
          ON p.worker_id = parent.worker_id AND p.submission_group = parent.submission_group
        WHERE parent.id = ?
        LIMIT 1
    ');
    $stmt->execute([$id]);
    $logs = json_decode((string)$stmt->fetchColumn(), true);
    $attempt = null;
    if (is_array($logs)) {
        foreach ($logs as $log) {
            if (is_array($log) && (int)($log['attempt_count'] ?? 0) === $attemptNumber) {
                $attempt = $log;
                break;
            }
        }
    }
    $filePath = is_array($attempt) ? ($attempt['image_path'] ?? null) : null;
    if (!is_string($filePath) || !preg_match('~^assets/uploads/verifications/[a-f0-9]{32}\.(jpg|png)$~D', $filePath)) {
        http_response_code(404);
        die('Identity attempt photo not found.');
    }
    $downloadName = 'identity_attempt_' . $id . '_' . $attemptNumber;
} elseif ($type === 'certification' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT c.file_path, c.cert_name, wp.user_id AS worker_user_id
        FROM worker_certifications c
        JOIN worker_profiles wp ON wp.id = c.worker_id
        WHERE c.id = ?
    ');
    $stmt->execute([$id]);
    $doc = $stmt->fetch();

    if (!$doc) {
        http_response_code(404);
        die('Certification document not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$doc['worker_user_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $doc['file_path'];
    $downloadName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $doc['cert_name']);
} elseif ($type === 'proof' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT b.proof_image, b.customer_id, b.worker_id
        FROM bookings b
        WHERE b.id = ?
    ');
    $stmt->execute([$id]);
    $booking = $stmt->fetch();

    if (!$booking || empty($booking['proof_image'])) {
        http_response_code(404);
        die('Completion proof image not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$booking['customer_id'] !== $userId && (int)$booking['worker_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $booking['proof_image'];
    $downloadName = 'booking_' . $id . '_proof';
} elseif ($type === 'job' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT b.job_photo, b.customer_id, b.worker_id
        FROM bookings b
        WHERE b.id = ?
    ');
    $stmt->execute([$id]);
    $booking = $stmt->fetch();

    if (!$booking || empty($booking['job_photo'])) {
        http_response_code(404);
        die('Job photo not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$booking['customer_id'] !== $userId && (int)$booking['worker_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $booking['job_photo'];
    $downloadName = 'booking_' . $id . '_job';
} elseif ($type === 'complaint' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT c.evidence_file, c.complainant_id, c.against_id
        FROM complaints c
        WHERE c.id = ?
    ');
    $stmt->execute([$id]);
    $complaint = $stmt->fetch();

    if (!$complaint || empty($complaint['evidence_file'])) {
        http_response_code(404);
        die('Evidence file not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$complaint['complainant_id'] !== $userId && (int)$complaint['against_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $complaint['evidence_file'];
    $downloadName = 'complaint_' . $id . '_evidence';
} elseif ($type === 'portfolio' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT p.file_path, p.status, wp.user_id AS worker_user_id
        FROM portfolio_images p
        JOIN worker_profiles wp ON wp.id = p.worker_id
        WHERE p.id = ?
    ');
    $stmt->execute([$id]);
    $img = $stmt->fetch();

    if (!$img) {
        http_response_code(404);
        die('Portfolio image not found.');
    }

    // Approved portfolio images are public; pending/rejected require Admin or owner
    if ($img['status'] !== 'approved') {
        if ($userRole !== ROLE_ADMIN && (int)$img['worker_user_id'] !== $userId) {
            http_response_code(403);
            die('Access denied.');
        }
    }

    $filePath = $img['file_path'];
    $downloadName = 'portfolio_' . $id;
} elseif ($type === 'worker_id_doc' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT wp.id_document, wp.user_id AS worker_user_id
        FROM worker_profiles wp
        WHERE wp.user_id = ?
    ');
    $stmt->execute([$id]);
    $doc = $stmt->fetch();

    if (!$doc || empty($doc['id_document'])) {
        http_response_code(404);
        die('Worker ID document not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$doc['worker_user_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $doc['id_document'];
    $downloadName = 'worker_' . $id . '_id_document';
} elseif ($type === 'resume' && $id > 0) {
    $stmt = $pdo->prepare('
        SELECT wp.resume_file_path, wp.user_id AS worker_user_id, u.name AS worker_name
        FROM worker_profiles wp
        JOIN users u ON u.id = wp.user_id
        WHERE wp.id = ?
    ');
    $stmt->execute([$id]);
    $doc = $stmt->fetch();

    if (!$doc || empty($doc['resume_file_path'])) {
        http_response_code(404);
        die('Resume document not found.');
    }

    if ($userRole !== ROLE_ADMIN && (int)$doc['worker_user_id'] !== $userId) {
        http_response_code(403);
        die('Access denied.');
    }

    $filePath = $doc['resume_file_path'];
    $downloadName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string)($doc['worker_name'] ?? 'Worker')) . '_Resume';
}

if (!$filePath) {
    http_response_code(400);
    die('Invalid document request parameters.');
}

// Resolve only type-specific, randomized document basenames.
$baseDir = realpath(dirname(__DIR__));
$basename = basename(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $filePath));
if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*\.[A-Za-z0-9]+$/D', $basename)) {
    http_response_code(404);
    die('The requested file could not be found on disk.');
}

$typeDirectoryMap = [
    'verification' => 'verifications',
    'identity_attempt' => 'verifications',
    'worker_id_doc' => 'verifications',
    'certification' => 'certifications',
    'proof' => 'proofs',
    'job' => 'jobs',
    'complaint' => 'complaints',
    'portfolio' => 'portfolio',
    'resume' => 'resumes',
];
$documentDirectory = $typeDirectoryMap[$type] ?? null;
$possiblePaths = [];
if ($documentDirectory && in_array($documentDirectory, ['verifications', 'resumes'], true)
    && defined('PRIVATE_STORAGE_PATH') && is_string(PRIVATE_STORAGE_PATH)) {
    $possiblePaths[] = PRIVATE_STORAGE_PATH . DIRECTORY_SEPARATOR . $documentDirectory . DIRECTORY_SEPARATOR . $basename;
}
if ($documentDirectory) {
    $possiblePaths[] = $baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads'
        . DIRECTORY_SEPARATOR . $documentDirectory . DIRECTORY_SEPARATOR . $basename;
}

$realFullPath = null;
foreach ($possiblePaths as $candidate) {
    $candidateReal = realpath($candidate);
    if (!$candidateReal || !is_file($candidateReal)) continue;
    $allowedRoot = null;
    $privateRoot = defined('PRIVATE_STORAGE_PATH') && is_string(PRIVATE_STORAGE_PATH)
        ? realpath(PRIVATE_STORAGE_PATH)
        : false;
    if ($privateRoot && str_starts_with($candidateReal, $privateRoot . DIRECTORY_SEPARATOR)) {
        $allowedRoot = $privateRoot;
    } else {
        $allowedRoot = realpath($baseDir . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads');
    }
    if ($allowedRoot && str_starts_with($candidateReal, $allowedRoot . DIRECTORY_SEPARATOR)) {
        $realFullPath = $candidateReal;
        break;
    }
}

if (!$realFullPath) {
    http_response_code(404);
    die('The requested file could not be found on disk.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($realFullPath);
$ext = pathinfo($realFullPath, PATHINFO_EXTENSION);
$filename = ($downloadName ?: 'document') . '.' . $ext;

// Send headers
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($realFullPath));
header('Content-Disposition: inline; filename="' . addslashes($filename) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

readfile($realFullPath);
exit;
