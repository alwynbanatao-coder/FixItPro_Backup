<?php
require_once __DIR__ . '/profile_uploads.php';
require_once __DIR__.'/customer_declarations.php';
/** New registrations require one complete identity submission; historical rows stay valid. */
function workerIdentityKinds(string $documentType): array {
    return match ($documentType) {
        'Philippine Passport', 'Philippine National ID', "Driver's License", 'PRC Professional ID', 'UMID' => ['front', 'selfie'],
        default => throw new DomainException('Select a supported government ID type.'),
    };
}

function workerIdentityColumnCount(PDO $pdo): int {
    $q = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='worker_verifications' AND COLUMN_NAME IN ('submission_group','evidence_kind','capture_method')");
    return (int)$q->fetchColumn();
}

function workerIdentitySchemaReady(PDO $pdo): bool {
    if (workerIdentityColumnCount($pdo) !== 3) return false;
    $q = $pdo->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='worker_verifications' AND INDEX_NAME='uq_worker_identity_group_kind' AND NON_UNIQUE=0");
    return $q->fetchColumn() === 'worker_id,submission_group,evidence_kind';
}
function workerIdentityAttemptsSchemaReady(PDO $pdo): bool {
    $q = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='worker_identity_prechecks'
          AND COLUMN_NAME IN ('attempt_count','escalated_at','escalation_reason','attempt_logs_json')");
    return (int)$q->fetchColumn() === 4;
}
// Shared authentication workflow policies; no schema changes or implicit writes.
function clearAuthChallenge(): void {
    foreach (['pending_user','pending_register','otp_mode','login_otp','otp_time','otp_attempts','otp_resend_count'] as $key) unset($_SESSION[$key]);
}

function safeAuthRedirect(mixed $target, ?string $role = null): ?string {
    if (!is_string($target) || $target === '' || preg_match('/[\\\\\x00-\x20]/', $target) || !str_starts_with($target, '/') || str_starts_with($target, '//')) return null;
    $path=parse_url($target,PHP_URL_PATH);
    if (!is_string($path) || str_contains(rawurldecode($path),'..') || str_contains(rawurldecode($path),'\\') || str_contains(rawurldecode($path),'//')) return null;
    $base=rtrim((string)(parse_url(BASE_URL,PHP_URL_PATH)??''),'/');
    $local=$base!==''&&str_starts_with($path,$base.'/')?substr($path,strlen($base)):$path;
    if ($role!==null && !str_starts_with($local,'/'.$role.'/') && !in_array($local,['/chat.php','/quotation_requests.php'],true)) return null;
    return $target;
}

/** A supplied Philippine mobile is contact information, not proof of ownership. */
function normalizeRegistrationMobile(mixed $phone): ?string {
    if (!is_string($phone)) return null;
    $phone = trim($phone);
    if (preg_match('/\A09[0-9]{9}\z/', $phone)) return $phone;
    if (preg_match('/\A\+639[0-9]{9}\z/', $phone)) return '0' . substr($phone, 3);
    return null;
}

/** Only an unchanged, still usable challenge in this PHP session can resume without a new attempt. */
function canResumeCustomerRegistration(array $session, array $submitted, ?int $now = null): bool {
    $now = $now ?? time();
    $pending = $session['pending_register'] ?? null;
    $issued = $session['otp_time'] ?? null;
    $code = $session['login_otp'] ?? null;
    if (($session['otp_mode'] ?? null) !== 'register' || !is_array($pending)
        || ($pending['role'] ?? null) !== 'customer' || empty($pending['terms_accepted']) || empty($pending['adult_declared']) || empty($pending['safety_accepted'])
        || !is_int($issued) || $issued > $now || $now - $issued >= 300
        || !is_string($code) || !preg_match('/\A[0-9]{6}\z/', $code)
        || !is_int($session['otp_attempts'] ?? null) || $session['otp_attempts'] >= 3
        || ($submitted['role'] ?? null) !== 'customer' || empty($submitted['terms_accepted'])
        || !is_string($pending['password'] ?? null) || !is_string($submitted['password'] ?? null)
        || !password_verify($submitted['password'], $pending['password'])) return false;

    $pendingPhone = normalizeRegistrationMobile($pending['phone'] ?? null);
    return $pendingPhone !== null && $pendingPhone === normalizeRegistrationMobile($submitted['phone'] ?? null)
        && ($pending['name'] ?? null) === ($submitted['name'] ?? null)
        && ($pending['email'] ?? null) === ($submitted['email'] ?? null);
}

/** Legacy in-flight challenges must restart when newly required data is absent. */
function pendingRegistrationRestartReason(array $pending): ?string {
    if (!in_array($pending['role'] ?? null, ['customer', 'worker'], true)
        || !is_string($pending['name'] ?? null) || trim($pending['name']) === ''
        || !filter_var($pending['email'] ?? null, FILTER_VALIDATE_EMAIL)
        || normalizeRegistrationMobile($pending['phone'] ?? null) === null
        || (($pending['role'] ?? null) === 'customer' && (empty($pending['terms_accepted'])||empty($pending['adult_declared'])||empty($pending['safety_accepted'])))) {
        return 'Your earlier registration is missing required contact details or agreement. Please complete the form again to receive a new email code.';
    }
    return null;
}

/** Serialize per-IP and per-email registration limits across browser sessions. */
function recordCustomerRegistrationAttempt(PDO $pdo, string $email, mixed $ip): bool {
    if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) return false;
    $ipKey = 'register:ip:' . hash('sha256', $ip);
    $emailKey = 'register:email:' . hash('sha256', strtolower($email));
    $locks = [];
    try {
        foreach ([$ipKey, $emailKey] as $key) {
            $name = 'auth-register:' . substr(hash('sha256', DB_NAME . ':' . $key), 0, 48);
            $q = $pdo->prepare('SELECT GET_LOCK(?, 3)');
            $q->execute([$name]);
            if ((int)$q->fetchColumn() !== 1) return false;
            $locks[] = $name;
        }
        $count = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE email=? AND attempted_at >= NOW() - INTERVAL 15 MINUTE');
        $count->execute([$ipKey]);
        if ((int)$count->fetchColumn() >= 30) return false;
        $count->execute([$emailKey]);
        if ((int)$count->fetchColumn() >= 8) return false;
        $insert = $pdo->prepare('INSERT INTO login_attempts (email, ip_address, success) VALUES (?, NULL, 1)');
        $insert->execute([$ipKey]);
        $insert->execute([$emailKey]);
        return true;
    } finally {
        foreach (array_reverse($locks) as $name) {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }
}

/** Serialize the password check and attempt record for each account. */
function verifyThrottledPassword(PDO $pdo, string $identifier, string $password, ?string $ip): array {
    $query = $pdo->prepare('SELECT * FROM users WHERE is_active = 1 AND (email = ? OR (role = "admin" AND name = ?)) ORDER BY (email = ?) DESC, id LIMIT 1');
    $query->execute([$identifier, $identifier, $identifier]);
    $user = $query->fetch();
    $key = $user ? 'password:account:' . $user['id'] : 'password:unknown:' . hash('sha256', $ip ?? '');
    $lockName = 'auth-password:' . substr(hash('sha256', DB_NAME . ':' . $key), 0, 48);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 3)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) {
        throw new DomainException('Sign-in is busy. Please try again shortly.');
    }

    try {
        // Count legacy attempts during rollout as well as the new shared account key.
        $email = $user ? $user['email'] : $identifier;
        $alias = $user && $user['role'] === ROLE_ADMIN ? $user['name'] : $email;
        $attempts = $pdo->prepare('SELECT COUNT(*) AS failed_count, MIN(attempted_at) AS oldest_attempt FROM login_attempts WHERE email IN (?, ?, ?) AND success = 0 AND attempted_at >= NOW() - INTERVAL ? MINUTE');
        $attempts->execute([$key, $email, $alias, LOGIN_LOCKOUT_MINUTES]);
        $result = $attempts->fetch();
        if ((int)$result['failed_count'] >= MAX_LOGIN_ATTEMPTS) {
            $elapsed = max(0, time() - strtotime($result['oldest_attempt']));
            $minutes = max(1, (int)ceil((LOGIN_LOCKOUT_MINUTES * 60 - $elapsed) / 60));
            throw new DomainException('Too many failed attempts. Please try again in ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . '.');
        }
        $valid = $user && password_verify($password, $user['password']);
        $pdo->prepare('INSERT INTO login_attempts (email, ip_address, success) VALUES (?, ?, ?)')->execute([$key, $ip, $valid ? 1 : 0]);
        if (!$valid) {
            throw new DomainException('Invalid email or password.');
        }
        return $user;
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}

/** Delivery succeeds before a new challenge replaces the previous code. */
function deliverAuthOtp(?int $now = null, bool $resend = false): void {
    $now=$now??time();$mode=$_SESSION['otp_mode']??'';
    $subject=$mode==='register'?($_SESSION['pending_register']??null):($_SESSION['pending_user']??null);
    if (!in_array($mode,['register','login','email_verify'],true) || !is_array($subject) || !is_string($subject['email']??null)) throw new DomainException('Please restart registration or sign-in.');
    if ($resend && $now-(int)($_SESSION['otp_time']??0)<60) throw new DomainException('Please wait before requesting a new code.');
    if ($resend && (int)($_SESSION['otp_resend_count']??0)>=5) throw new DomainException('Too many resend attempts. Please wait 15 minutes before restarting registration or sign-in.');
    // A new session/challenge must not bypass the email delivery limit.
    // Purpose-hashed identifiers keep OTP events separate from password failures.
    $pdo=getDB();$key='otp:'.hash('sha256',$mode.':'.strtolower($subject['email']));$lock='auth-otp:'.substr(hash('sha256',DB_NAME.':'.$key),0,40);
    $q=$pdo->prepare('SELECT GET_LOCK(?,5)');$q->execute([$lock]);
    if((int)$q->fetchColumn()!==1)throw new DomainException('Please wait before requesting another code.');
    try {
    $q=$pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE email=? AND attempted_at>DATE_SUB(NOW(),INTERVAL 15 MINUTE)');$q->execute([$key]);
    if((int)$q->fetchColumn()>=6)throw new DomainException('Too many code requests. Please wait 15 minutes and try again.');
    $pdo->prepare('INSERT INTO login_attempts(email,ip_address,success) VALUES (?,NULL,1)')->execute([$key]);
    do { $code=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT); } while($code===($_SESSION['login_otp']??null));
    $html='<p>Your FixItPro verification code is <strong>'.e($code).'</strong>.</p><p>This code expires in 5 minutes.</p>';
    if (!sendAppEmail($subject['email'],'Your FixItPro verification code',$html,false)) throw new DomainException('We could not deliver your code. Please try again later.');
    $_SESSION['login_otp']=$code;$_SESSION['otp_time']=$now;$_SESSION['otp_attempts']=0;
    if($resend)$_SESSION['otp_resend_count']=(int)($_SESSION['otp_resend_count']??0)+1;
    } finally {$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
}

function beginAuthOtp(array $subject,string $mode): void {
    clearAuthChallenge();
    $_SESSION[$mode==='register'?'pending_register':'pending_user']=$subject;
    $_SESSION['otp_mode']=$mode;$_SESSION['otp_resend_count']=0;
    try { deliverAuthOtp(); } catch(Throwable $e) {clearAuthChallenge();throw $e;}
}

function validateAuthOtp(mixed $code,?int $now=null): void {
    $now=$now??time();$issued=$_SESSION['otp_time']??null;$expected=$_SESSION['login_otp']??null;
    if(!is_int($issued)||$issued>$now||$now-$issued>=300||!is_string($expected)||!preg_match('/^\d{6}$/D',$expected)) throw new DomainException('Your code has expired. Please request a new one below.');
    $used=(int)($_SESSION['otp_attempts']??0);
    if($used>=3)throw new DomainException('Too many failed attempts. Please request a new code.');
    if(!is_string($code)||!preg_match('/^\d{6}$/D',$code)||!hash_equals($expected,$code)) {
        $_SESSION['otp_attempts']=$used+1;$left=max(0,2-$used);
        throw new DomainException($left?'Incorrect code — '.$left.' attempt(s) remaining.':'Too many failed attempts. Please request a new code.');
    }
}

function registerVerifiedAccount(PDO $pdo,array $data): array {
    if(!in_array($data['role']??null,['customer','worker'],true))throw new DomainException('Invalid registration role.');
    $phone = normalizeRegistrationMobile($data['phone']??null);
    if ($phone===null) throw new DomainException('Please restart registration and enter a valid Philippine mobile number.');
    $data['phone']=$phone;
    if ($data['role']==='customer') {
        validateCustomerDeclarations($data);
        if (empty($data['terms_accepted']) || !is_string($data['name']??null)
            || trim($data['name'])==='' || !filter_var($data['email']??null,FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Please restart registration and check your contact details and agreement.');
        }
    }
    $evidence = [];
    $frontPrecheck = null;
    if ($data['role']==='worker') {
        if (!workerIdentitySchemaReady($pdo)) throw new DomainException('Worker identity registration is being updated. Please try again later.');
        if (!workerIdentityAttemptsSchemaReady($pdo)) throw new DomainException('Worker identity attempt history is being updated. Please try again later.');
        $type = (string)($data['identity_type']??'');
        $required = workerIdentityKinds($type);
        $evidence = $data['identity_evidence']??null;
        if (!is_array($evidence) || array_keys($evidence)!==$required || !in_array($data['capture_method']??null,['camera_claimed','manual_upload'],true))
            throw new DomainException('Complete your ID evidence and selfie before verifying your account.');
        $frontPrecheck = $data['identity_precheck'] ?? null;
        if (!is_array($frontPrecheck) || !workerIdentityPrecheckSubmissionAllowed($frontPrecheck)
            || ($frontPrecheck['document_type'] ?? '') !== $type
            || ($frontPrecheck['registered_name'] ?? '') !== ($data['name'] ?? '')) {
            throw new DomainException('Complete the ID checks or finish the three-attempt manual-review path before submitting.');
        }
        foreach ($evidence as $path) {
            if (!is_string($path)) throw new DomainException('Identity evidence is unavailable. Please restart registration.');
            profileUploadFile($path,'verifications');
        }
        if (!hash_equals((string)($frontPrecheck['sha256'] ?? ''), hash_file('sha256', profileUploadFile($evidence['front'], 'verifications')))) {
            throw new DomainException('The submitted ID photo does not match the photo that was checked.');
        }
    }
    $attemptRecovery = null;
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT id FROM users WHERE email=?');$q->execute([$data['email']]);
        if($q->fetchColumn())throw new DomainException($data['role']==='customer'
            ? 'Registration cannot be completed with these details. Please sign in or recover your account if you have one.'
            : 'An account with this email already exists. Please sign in.');
        $pdo->prepare('INSERT INTO users(name,email,password,role,phone,email_verified_at) VALUES (?,?,?,?,?,NOW())')->execute([$data['name'],$data['email'],$data['password'],$data['role'],$data['phone']]);
        $id=(int)$pdo->lastInsertId();
        if($data['role']==='customer' && customerDeclarationsReady($pdo))saveCustomerDeclarations($pdo,$id,$data);
        if($data['role']==='worker') {
            $pdo->prepare('INSERT INTO worker_profiles(user_id,id_document) VALUES (?,?)')->execute([$id,$evidence['front']]);$profile=(int)$pdo->lastInsertId();
            $group=bin2hex(random_bytes(16));
            $insert=$pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,submission_group,evidence_kind,capture_method,status) VALUES (?,?,?,?,?,?,'pending')");
            foreach ($evidence as $kind=>$path) $insert->execute([$profile,$type,$path,$group,$kind,$data['capture_method']]);
            $attemptRecovery = new ProfileUploadRecovery('worker_identity_attempt_history', $id);
            $attemptLogs = persistWorkerIdentityAttemptLogs($attemptRecovery, $frontPrecheck['attempt_logs']);
            $qualityResults = ['front' => ['status' => 'pass', 'reasons' => $frontPrecheck['quality_reasons'] ?? []]];
            $isEscalated = ($frontPrecheck['status'] ?? '') === 'escalated';
            $failedCheckKeys = array_keys($frontPrecheck['failed_checks'] ?? []);
            $failedLabels = [];
            if (in_array('government_id_type', $failedCheckKeys, true)) $failedLabels[] = 'Government ID Type';
            if (in_array('registered_name', $failedCheckKeys, true)) $failedLabels[] = 'Registered Name';
            $escalationReason = $isEscalated
                ? (implode(' and ', $failedLabels) . ' did not match after three passing-quality attempts.')
                : null;
            $ocrPayload = [
                'engine' => 'tesseract',
                'language' => 'eng',
                'images' => [
                    'front' => [
                        'status' => $frontPrecheck['diagnostics']['ocr_status'] ?? 'ok',
                        'text' => $frontPrecheck['ocr_text'] ?? ''
                    ]
                ],
                'automated_checks' => [
                    'status' => strtoupper((string)$frontPrecheck['status']),
                    'attempt_count' => (int)$frontPrecheck['attempt_count'],
                    'max_attempts' => 3,
                    'escalated_to_admin' => $isEscalated,
                    'recommendation' => $isEscalated ? 'needs_manual_review' : 'prechecks_passed',
                    'escalation_reason' => $escalationReason,
                    'failed_checks' => $failedCheckKeys,
                    'attempt_logs' => $attemptLogs,
                    'name' => [
                        'status' => $frontPrecheck['name_status'] ?? 'match',
                        'candidate' => $frontPrecheck['extracted_candidate'] ?? null,
                        'reason' => ($frontPrecheck['name_status'] ?? '') === 'match' ? 'name_components_agree' : 'name_failed_automated_check'
                    ],
                    'document_type' => [
                        'status' => $frontPrecheck['doc_type_status'] ?? 'match',
                        'detected' => $frontPrecheck['document_type'] ?? $type,
                        'reason' => 'document_type_check_completed'
                    ],
                    'duplicate' => ['possible_duplicate' => false, 'signals' => [], 'scan_complete' => true],
                    'image_quality' => $qualityResults
                ]
            ];
            $nameComp = match($frontPrecheck['name_status'] ?? '') { 'match' => 'match', 'mismatch' => 'mismatch', default => 'inconclusive' };
            $attemptLogsJson = json_encode($attemptLogs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (strlen($attemptLogsJson) > 65535) throw new DomainException('ID screening history is too large to submit. Please repeat the ID check.');
            $insPre = $pdo->prepare("INSERT INTO worker_identity_prechecks
                (worker_id,submission_group,status,image_quality_results,ocr_results,name_comparison,possible_duplicate,
                 authenticity_status,recommendation,attempt_count,escalated_at,escalation_reason,attempt_logs_json,created_at,updated_at)
                VALUES (?,?,'ready_for_review',?,?,?,0,'not_checked','review',?,CASE WHEN ?=1 THEN NOW() ELSE NULL END,?,?,NOW(),NOW())");
            $insPre->execute([
                $profile,
                $group,
                json_encode($qualityResults, JSON_THROW_ON_ERROR),
                json_encode($ocrPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $nameComp,
                (int)$frontPrecheck['attempt_count'],
                $isEscalated ? 1 : 0,
                $escalationReason,
                $attemptLogsJson
            ]);
        }
        $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$id]);$user=$q->fetch();
        if(!$user)throw new RuntimeException('Registration did not return an account.');
        $pdo->commit();
        if ($attemptRecovery) $attemptRecovery->finish('committed');
        unset($_SESSION['identity_precheck_results']);
        ProfileUploadRecovery::finishRegistration($data['upload_recovery']??null,'committed');return $user;
    } catch(Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        if ($attemptRecovery) {
            $attemptRecovery->cleanupRolledBackIdentityFiles($pdo);
            $attemptRecovery->finish('rolled_back');
        }
        ProfileUploadRecovery::finishRegistration($data['upload_recovery']??null,'rolled_back_retained');
        if($e instanceof PDOException && $e->getCode()==='23000')throw new DomainException($data['role']==='customer'
            ? 'Registration cannot be completed with these details. Please sign in or recover your account if you have one.'
            : 'An account with this email already exists. Please sign in.');
        throw $e;
    }
}

/** Recheck a password/OAuth-backed identity before issuing an authenticated session. */
function currentAuthAccount(PDO $pdo,array $expected,bool $verifyEmail=false): array {
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT * FROM users WHERE id=? FOR UPDATE');$q->execute([(int)($expected['id']??0)]);$user=$q->fetch();
        if(!$user||!(bool)$user['is_active']||$user['role']!==($expected['role']??null)||$user['email']!==($expected['email']??null)||!hash_equals((string)$user['password'],(string)($expected['password']??'')))throw new DomainException('This sign-in is no longer valid. Please sign in again.');
        if($verifyEmail) {
            $pdo->prepare('UPDATE users SET email_verified_at=COALESCE(email_verified_at,NOW()) WHERE id=?')->execute([$user['id']]);
            $pdo->prepare('UPDATE email_verifications SET used=1 WHERE user_id=? AND used=0')->execute([$user['id']]);
            $q->execute([$user['id']]);$user=$q->fetch();
        }
        $pdo->commit();return $user;
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** Validate new passwords without changing verification of existing hashes. */
function newPasswordError(string $password): ?string {
    if (strlen($password) < 8) return 'Password must be at least 8 characters.';
    if (strlen($password) > 72) return 'Password must be at most 72 bytes. Some characters use multiple bytes.';
    if (str_contains($password, "\0")) return 'Password cannot contain a null character.';
    return null;
}

/** Consume legacy email/reset links under the same account -> token lock order. */
function consumeAccountToken(PDO $pdo,mixed $token,string $kind,?string $password=null): array {
    if(!in_array($kind,['verify','reset'],true))throw new LogicException('Invalid token purpose.');
    if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new DomainException('This link is invalid or expired.');
    if ($kind === 'reset' && ($passwordError = newPasswordError($password ?? '')) !== null) {
        throw new InvalidArgumentException($passwordError);
    }
    $table=$kind==='verify'?'email_verifications':'password_resets';$hash=hash('sha256',$token);
    $q=$pdo->prepare('SELECT user_id FROM '.$table.' WHERE token_hash=? LIMIT 1');$q->execute([$hash]);$id=(int)$q->fetchColumn();
    if(!$id)throw new DomainException('This link is invalid or expired.');
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1 FOR UPDATE');$q->execute([$id]);$user=$q->fetch();
        if(!$user)throw new DomainException('This link is invalid or expired.');
        $q=$pdo->prepare('SELECT id FROM '.$table.' WHERE user_id=? AND token_hash=? AND used=0 AND expires_at>NOW() FOR UPDATE');$q->execute([$id,$hash]);
        if(!$q->fetchColumn())throw new DomainException('This link is invalid or expired.');
        if($kind==='verify')$pdo->prepare('UPDATE users SET email_verified_at=COALESCE(email_verified_at,NOW()) WHERE id=?')->execute([$id]);
        else {
            $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),$id]);
        }
        $pdo->prepare('UPDATE '.$table.' SET used=1 WHERE user_id=? AND used=0')->execute([$id]);
        $pdo->commit();return $user;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** Lock and rate-limit the existing email-token workflows; failed delivery rolls back. */
function sendAccountToken(PDO $pdo,int $userId,string $kind): bool {
    if(!in_array($kind,['verify','reset'],true))throw new LogicException('Invalid token purpose.');
    $table=$kind==='verify'?'email_verifications':'password_resets';$minutes=$kind==='verify'?1440:30;
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT * FROM users WHERE id=? AND is_active=1 FOR UPDATE');$q->execute([$userId]);$user=$q->fetch();
        if(!$user||($kind==='verify'&&!empty($user['email_verified_at']))){$pdo->commit();return false;}
        $q=$pdo->prepare('SELECT COUNT(*) AS recent,MAX(created_at) AS latest FROM '.$table.' WHERE user_id=? AND created_at>DATE_SUB(NOW(),INTERVAL 1 HOUR)');$q->execute([$userId]);$rate=$q->fetch();
        if((int)$rate['recent']>=5||(!empty($rate['latest'])&&time()-strtotime($rate['latest'])<60))throw new DomainException('Please wait before requesting another email.');
        $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
        $url=buildTrustedAppUrl(defined('APP_URL')?APP_URL:'',BASE_URL,APP_ENV,$kind==='verify'?'verify-email.php':'reset-password.php',['token'=>$token]);
        $pdo->prepare('INSERT INTO '.$table.' (user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(),INTERVAL '.$minutes.' MINUTE))')->execute([$userId,$hash]);
        $subject=$kind==='verify'?'Verify your FixItPro email address':'Reset your FixItPro password';
        $body='<p>Hi '.e($user['name']).',</p><p><a href="'.e($url).'">'.$subject.'</a></p><p>This link expires in '.$minutes.' minutes.</p>';
        if(!sendAppEmail($user['email'],$subject,$body,false))throw new DomainException('We could not deliver the email. Please try again later.');
        $pdo->prepare('UPDATE '.$table.' SET used=1 WHERE user_id=? AND token_hash<>? AND used=0')->execute([$userId,$hash]);
        $pdo->commit();return true;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
