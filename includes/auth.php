<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/svg_icons.php';
require_once __DIR__ . '/auth_workflows.php';
require_once __DIR__ . '/booking_intent.php';
require_once __DIR__ . '/classes/BookingPricing.php';

function isolatedSessionCookiePath(): string {
    $base = rtrim((string)(parse_url(BASE_URL, PHP_URL_PATH) ?? ''), '/');
    return $base === '' ? '/' : $base . '/';
}

if (session_status() === PHP_SESSION_NONE) {
    $targetSessionName = defined('SESSION_NAME') ? SESSION_NAME : 'FIXITPRO_BACKUP_SESSID';
    if (session_name() !== $targetSessionName) {
        session_name($targetSessionName);
    }
    if (PHP_SAPI !== 'cli') {
        $testSessionPath = realpath(session_save_path());
        $testTempRoot = realpath(sys_get_temp_dir());
        $testSessionPathIsolated = false;
        if (PHP_SAPI === 'cli-server'
            && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            && getenv('FIXITPRO_PHASE3B_TEST') === '1'
            && getenv('DB_NAME') === 'skilledworker_backupdb_test'
            && getenv('DB_PORT') === '3307'
            && $testSessionPath && $testTempRoot
            && str_starts_with(strtolower(str_replace('\\', '/', $testSessionPath)),
                strtolower(str_replace('\\', '/', $testTempRoot)) . '/')) {
            $testDb = getDB();
            $testSessionPathIsolated = $testDb->query('SELECT DATABASE()')->fetchColumn() === 'skilledworker_backupdb_test'
                && (int)$testDb->query('SELECT @@port')->fetchColumn() === 3307;
        }
        $isolatedSavePath = BASE_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'sessions';
        if (!$testSessionPathIsolated && !is_dir($isolatedSavePath)) {
            @mkdir($isolatedSavePath, 0700, true);
        }
        $htaccessPath = $isolatedSavePath . DIRECTORY_SEPARATOR . '.htaccess';
        if (!$testSessionPathIsolated && is_dir($isolatedSavePath) && !is_file($htaccessPath)) {
            @file_put_contents($htaccessPath, "Require all denied\n");
        }
        if (!$testSessionPathIsolated && is_dir($isolatedSavePath) && is_writable($isolatedSavePath)) {
            session_save_path($isolatedSavePath);
        }
        if (!headers_sent()) {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['SERVER_PORT'] ?? null) == 443);
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => isolatedSessionCookiePath(),
                'domain'   => '',
                'secure'   => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }
    session_start();
}

// ── Checks ──────────────────────────────────────────────────
function isLoggedIn(): bool {
    return isset($_SESSION['user_id']);
}

function hasRole(string $role): bool {
    return isLoggedIn() && ($_SESSION['user_role'] ?? null) === $role;
}

// ── Guards ───────────────────────────────────────────────────
function requireLogin(?string $role = null): void {
    $isApi = str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/') 
          || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'));

    if (!isLoggedIn()) {
        if ($isApi) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Authentication required. Please log in.']);
            exit;
        }
        redirect('/login.php');
    }

    $user = getCurrentUser();
    if (!$user) {
        $_SESSION = [];
        if (session_id()) {
            session_destroy();
        }
        if ($isApi) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Account deactivated or suspended.']);
            exit;
        }
        flash('error', 'Your account has been deactivated or suspended. Please contact support.');
        redirect('/login.php');
    }

    // A session remains insufficient if email verification was later revoked.
    // The existing CSRF-protected resend action may still serve legacy sessions.
    if ($user['role'] !== ROLE_ADMIN && empty($user['email_verified_at'])
        && !(basename($_SERVER['SCRIPT_NAME'] ?? '') === 'resend-verification.php'
            && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST')) {
        $_SESSION = [];
        session_regenerate_id(true);
        if ($isApi) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Email verification is required. Please sign in again.']);
            exit;
        }
        flash('error', 'Verify your email before continuing. Sign in to request a new code.');
        redirect('/login.php');
    }

    // Refresh authorization from the database, never from a stale session role.
    $_SESSION['user_role'] = $user['role'];
    if ($role && $user['role'] !== $role) {
        if ($isApi) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Forbidden. Insufficient permissions.']);
            exit;
        }
        redirectToDashboard();
    }
}

function redirectToDashboard(): void {
    $role = $_SESSION['user_role'] ?? '';
    prepareBookingIntentForRole($_SESSION, $role);
    if ($role === ROLE_CUSTOMER) {
        $useDiscover = function_exists('getDB') && class_exists('BookingPricing') && BookingPricing::specificQuoteEnabled(getDB());
        if (!empty($_SESSION['redirect_after_login'])) {
            $dest = safeAuthRedirect($_SESSION['redirect_after_login'], ROLE_CUSTOMER);
            unset($_SESSION['redirect_after_login']);
            if ($dest !== null) {
                if ($useDiscover && str_ends_with((string)parse_url($dest, PHP_URL_PATH), '/customer/book.php')) {
                    $parsed = [];
                    parse_str((string)parse_url($dest, PHP_URL_QUERY), $parsed);
                    $services = bookingIntentServices($parsed['services'] ?? ($_SESSION['pending_booking']['services'] ?? null));
                    $query = http_build_query(array_filter([
                        'worker_id' => bookingIntentId($parsed['worker_id'] ?? null),
                        'category'  => bookingIntentId($parsed['category'] ?? ($parsed['category_id'] ?? null)),
                        'services'  => $services ? implode(',', $services) : null,
                    ], static fn($v) => $v !== null && $v !== ''));
                    redirect('/customer/discover.php' . ($query !== '' ? '?' . $query : ''));
                }
                redirect($dest);
            }
        }
        if (!empty($_SESSION['pending_booking'])) {
            $pb = $_SESSION['pending_booking'];
            $services = $useDiscover && !empty($pb['services']) ? implode(',', $pb['services']) : null;
            $query = http_build_query(array_filter([
                'worker_id'   => $pb['worker_id'] ?? null,
                ($useDiscover ? 'category' : 'category_id') => $pb['category_id'] ?? null,
                'services'    => $services,
            ], static fn($v) => $v !== null && $v !== ''));
            redirect('/customer/' . ($useDiscover ? 'discover.php' : 'book.php') . ($query ? '?' . $query : ''));
        }
        redirect('/customer/dashboard.php');
    }

    match ($role) {
        ROLE_WORKER   => redirect('/worker/dashboard.php'),
        ROLE_ADMIN    => redirect('/admin/dashboard.php'),
        default       => redirect('/login.php'),
    };
}

function redirectIfLoggedIn(): void {
    if (isLoggedIn()) {
        $user = getCurrentUser();
        if (!$user) { $_SESSION = []; session_regenerate_id(true); return; }
        $_SESSION['user_role'] = $user['role'];
        redirectToDashboard();
    }
}

// ── Current User ─────────────────────────────────────────────
function getCurrentUser(): ?array {
    if (!isLoggedIn()) return null;
    static $cached = false;
    static $cachedUserId = null;
    if ($cached !== false && $cachedUserId === (int)$_SESSION['user_id']) return $cached;
    $cachedUserId = (int)$_SESSION['user_id'];
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND is_active = 1');
    $stmt->execute([$_SESSION['user_id']]);
    $cached = $stmt->fetch() ?: null;
    // Keep the saved customer home pin out of the general session user object.
    if ($cached) {
        unset($cached['default_barangay'], $cached['default_landmark'], $cached['default_lat'], $cached['default_lng']);
    }
    $credentialStamp = $_SESSION['auth_credential_stamp'] ?? null;
    if ($cached && $credentialStamp !== null && (!is_string($credentialStamp)
        || !hash_equals($credentialStamp, hash('sha256', (string)$cached['password'])))) {
        $cached = null;
    }
    return $cached;
}

function getCurrentWorkerProfile(): ?array {
    if (!hasRole(ROLE_WORKER)) return null;
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT * FROM worker_profiles WHERE user_id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch() ?: null;
}

// ── Login / Logout ───────────────────────────────────────────
function loginUser(array $user): void {
    prepareBookingIntentForRole($_SESSION, (string)$user['role']);
    clearAuthChallenge();
    unset($_SESSION['csrf_token']);
    session_regenerate_id(true);
    $_SESSION['user_id']   = $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['auth_credential_stamp'] = hash('sha256', (string)$user['password']);
}

function logoutUser(): void {
    $_SESSION = [];
    if (PHP_SAPI !== 'cli' && !headers_sent() && ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'] ?? isolatedSessionCookiePath(),
            'domain'   => $params['domain'] ?? '',
            'secure'   => (bool)($params['secure'] ?? false),
            'httponly' => (bool)($params['httponly'] ?? true),
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_unset();
        session_destroy();
    }
    redirect('/login.php');
}

function googleOAuthHttpRequest(string $url, array $options): string|false {
    $ch = curl_init($url);
    if ($ch === false) {
        return false;
    }
    curl_setopt_array($ch, $options);
    $response = curl_exec($ch);
    curl_close($ch);
    return $response;
}

// ── Helpers ──────────────────────────────────────────────────
function redirect(string $path): void {
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
        header('Location: ' . $path);
        exit;
    }
    if (str_starts_with($path, BASE_URL)) {
        header('Location: ' . $path);
        exit;
    }
    header('Location: ' . BASE_URL . $path);
    exit;
}

function e(string $str): string {
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

function formatServiceQuantityLabel(mixed $quantity, ?string $unit = null): string {
    $quantityText = trim((string)$quantity);
    if ($quantityText !== '' && is_numeric($quantityText)) {
        if (strpbrk($quantityText, 'eE') !== false) {
            $quantityText = number_format((float)$quantityText, 12, '.', '');
        }

        $negative = str_starts_with($quantityText, '-');
        $unsigned = ltrim($quantityText, '+-');
        [$whole, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = rtrim($fraction, '0');
        $quantityText = $whole . ($fraction !== '' ? '.' . $fraction : '');
        if ($negative && $quantityText !== '0') {
            $quantityText = '-' . $quantityText;
        }
    }

    $unitText = trim((string)$unit);
    if ($quantityText === '') {
        return $unitText;
    }
    if ($unitText === '') {
        return $quantityText;
    }

    $unitPlurals = [
        'job' => 'jobs',
        'room' => 'rooms',
        'unit' => 'units',
        'hour' => 'hours',
        'meter' => 'meters',
        'piece' => 'pieces',
        'visit' => 'visits',
        'point' => 'points',
        'fixture' => 'fixtures',
        'item' => 'items',
    ];
    $unitKey = strtolower($unitText);
    if (in_array($unitKey, $unitPlurals, true)) {
        return $quantityText . ' ' . $unitText;
    }
    if (isset($unitPlurals[$unitKey]) && $quantityText !== '1') {
        $plural = $unitPlurals[$unitKey];
        $unitText = $unitText === strtoupper($unitText)
            ? strtoupper($plural)
            : ($unitText === strtolower($unitText) ? $plural : ucfirst($plural));
    }

    return $quantityText . ' ' . $unitText;
}

function jsonResponse(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function csrf(): string {
    if (!is_string($_SESSION['csrf_token'] ?? null) || $_SESSION['csrf_token'] === '') {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfToken(): string {
    return csrf();
}

function verifyCsrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!isValidCsrfToken($token)) {
        http_response_code(403);
        die('CSRF token mismatch.');
    }
}

/**
 * Verify CSRF token passed via GET parameter (?csrf=TOKEN).
 * Used for link-based actions (toggle availability, verify user, etc.)
 */
function verifyCsrfGet(): void {
    $token = $_GET['csrf'] ?? '';
    if (!isValidCsrfToken($token)) {
        http_response_code(403);
        die('Invalid CSRF token.');
    }
}

/** Fail closed for missing, malformed, or empty request/session tokens. */
function isValidCsrfToken(mixed $token): bool {
    $expected = $_SESSION['csrf_token'] ?? null;
    return is_string($expected) && $expected !== ''
        && is_string($token) && $token !== ''
        && hash_equals($expected, $token);
}

function flash(string $key, string $message): void {
    $_SESSION['flash'][$key] = $message;
}

function queueToast(string $type, string $message): void {
    if (!in_array($type, ['success', 'error', 'warning', 'info'], true)) return;
    $_SESSION['flash_toasts'][] = ['type' => $type, 'message' => $message];
}

function getFlash(string $key): ?string {
    $msg = $_SESSION['flash'][$key] ?? null;
    unset($_SESSION['flash'][$key]);
    return $msg;
}
