<?php
/**
 * FixItPro — Worker Per-Category Trade Credential Upload API (AJAX)
 * POST /api/worker_credentials.php
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/classes/WorkerSpecificServiceManagement.php';

header('Content-Type: application/json');

if (!isLoggedIn() || (($_SESSION['user_role'] ?? '') !== ROLE_WORKER)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Worker authentication required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

verifyCsrf();

$pdo = getDB();
$user = getCurrentUser();
$categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);

if (!$categoryId || $categoryId < 1) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Select a valid service category.']);
    exit;
}

$allowedTypesByCategory = static function (int $catId): array {
    if (in_array($catId, [1, 2], true)) {
        return ['tesda_nc2', 'tesda_nc3', 'prc_license'];
    }
    if ($catId === 6) {
        return ['tesda_nc2', 'tesda_nc3', 'denr_emb_clearance'];
    }
    return ['tesda_nc2', 'tesda_nc3', 'other_unclassified'];
};

$submittedType = trim((string)($_POST['credential_type'] ?? ''));
$allowedTypes = $allowedTypesByCategory((int)$categoryId);
if (workerEligibilitySchemaReady($pdo) && ($submittedType === '' || !in_array($submittedType, $allowedTypes, true))) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Choose a designated credential type for this category.']);
    exit;
}

try {
    $reused = false;
    $certId = submitWorkerDocument($pdo, (int)$user['id'], 'certification', $_POST, $_FILES['certificate'] ?? [], $reused);

    $stmt = $pdo->prepare(
        'SELECT wc.id, wc.cert_name, wc.status, wc.category_id, wc.credential_type, wc.issuing_body, wc.regulatory_scope, wc.expiry_date, c.name AS category_name
         FROM worker_certifications wc
         LEFT JOIN categories c ON c.id = wc.category_id
         WHERE wc.id = ?'
    );
    $stmt->execute([$certId]);
    $credential = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$credential) {
        throw new RuntimeException('Uploaded credential could not be loaded.');
    }

    $matchingServiceIds = [];
    $svcStmt = $pdo->prepare(
        'SELECT id, category_id, name, qualification_class, required_trade_code
         FROM service_catalog
         WHERE is_active = 1 AND available_for_new_bookings = 1'
    );
    $svcStmt->execute();
    foreach ($svcStmt->fetchAll(PDO::FETCH_ASSOC) as $service) {
        $role = null;
        if (($service['qualification_class'] ?? '') === 'professional_authorization') {
            $credType = (string)($credential['credential_type'] ?? '');
            if ($credType === 'prc_license') {
                $role = 'professional_authorization';
            } elseif (in_array($credType, ['tesda_nc2', 'tesda_nc3', 'denr_emb_clearance', 'contractor_license'], true)) {
                $role = 'technical_competency';
            } else {
                continue;
            }
        } elseif (($service['qualification_class'] ?? '') === 'technical_competency') {
            $role = 'technical_competency';
        }
        if ($role !== null && !WorkerSpecificServiceManagement::credentialMatchesServiceCompetency($service, $credential, $role)) {
            continue;
        }
        $matchingServiceIds[] = (int)$service['id'];
    }

    echo json_encode([
        'success' => true,
        'reused' => $reused,
        'message' => $reused
            ? 'This certificate is already in My Credentials. The existing submission was reused.'
            : 'Credential uploaded and ready to attach to your application.',
        'credential' => [
            'id' => (int)$credential['id'],
            'cert_name' => (string)$credential['cert_name'],
            'status' => (string)$credential['status'],
            'category_id' => $credential['category_id'] !== null ? (int)$credential['category_id'] : null,
            'category_name' => (string)($credential['category_name'] ?: 'General / Any category'),
            'credential_type' => (string)($credential['credential_type'] ?? ''),
            'expiry_date' => $credential['expiry_date'] ?: null,
            'view_url' => BASE_URL . '/api/serve_document.php?type=certification&id=' . (int)$credential['id'],
        ],
        'matching_service_ids' => $matchingServiceIds,
    ]);
} catch (Throwable $e) {
    $msg = ($e instanceof DomainException || $e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !$e instanceof PDOException))
        ? $e->getMessage()
        : 'Could not upload your credential. Please check the file and try again.';
    if ($e instanceof PDOException) {
        error_log('Worker AJAX credential upload failed: ' . $e->getMessage());
    }
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => $msg]);
}
