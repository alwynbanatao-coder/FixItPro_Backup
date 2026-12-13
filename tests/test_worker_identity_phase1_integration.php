<?php
// Run once on a fresh synthetic schema. Never accepts a configurable database name.
// Guided mode expects a local PHP server started with identity_ocr_test_prepend.php.
if (PHP_SAPI !== 'cli') exit(2);
const IDENTITY_PHASE1_TEST_DB = 'fixitpro_identity_ocr_clean_test';
if (!defined('AUTHORIZED_DATABASES')) {
    define('AUTHORIZED_DATABASES', ['skilledworker_backupdb', 'skilledworker_backupdb_test', IDENTITY_PHASE1_TEST_DB]);
}
putenv('DB_NAME=' . IDENTITY_PHASE1_TEST_DB);
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3307');
$guidedBaseUrl = ($argv[1] ?? '') === 'guided' ? (string)getenv('FIXITPRO_IDENTITY_TEST_URL') : '';
if (($argv[1] ?? '') === 'guided') {
    ob_start(); // Keep CLI session headers available across real HTTP precheck round trips.
    $urlParts = parse_url($guidedBaseUrl);
    if (!is_array($urlParts) || ($urlParts['scheme'] ?? '') !== 'http' || ($urlParts['host'] ?? '') !== '127.0.0.1'
        || ($urlParts['path'] ?? '') !== '/Skilledworkers2-backup-20261122') {
        throw new RuntimeException('Guided mode requires the isolated localhost identity test router URL.');
    }
    $sessionDir = __DIR__ . '/../storage/private/sessions';
    if (!is_dir($sessionDir) && !mkdir($sessionDir, 0700, true) && !is_dir($sessionDir)) {
        throw new RuntimeException('Isolated identity test sessions are unavailable.');
    }
    session_save_path($sessionDir);
} else {
    session_save_path(sys_get_temp_dir());
}
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
require_once __DIR__ . '/../includes/worker_identity_precheck.php';
require_once __DIR__ . '/../includes/worker_identity_checks.php';
$name = IDENTITY_PHASE1_TEST_DB;
$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname='.$name.';charset=utf8mb4', DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
function guarded(PDO $pdo): void {
    $v=$pdo->query('SELECT DATABASE() db,@@port port,@@datadir datadir')->fetch(PDO::FETCH_ASSOC);
    if ($v['db']!==IDENTITY_PHASE1_TEST_DB || (int)$v['port']!==3307
        || strcasecmp(rtrim(str_replace('/','\\',$v['datadir']),'\\'),'C:\\xampp\\mysql\\data')!==0)
        throw new RuntimeException('Refusing database write: test connection identity failed.');
}
function checkIdentity(bool $value,string $label): void {
    if (!$value) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label."\n";
}
if (($argv[1] ?? '') === 'recovery') {
    guarded($pdo);
    $fixture=__DIR__.'/../assets/uploads/verifications/phase2synthetic_clear.png';
    if (!is_file($fixture)) throw new RuntimeException('Synthetic recovery fixture unavailable.');
    $recovery=new ProfileUploadRecovery('worker_identity_resubmission',0);
    $relative=$recovery->save(['name'=>'synthetic.png','tmp_name'=>$fixture,'error'=>UPLOAD_ERR_OK,
        'size'=>filesize($fixture),'type'=>'image/png'],'verifications',['image/jpeg','image/png']);
    $absolute=profileUploadFile($relative,'verifications');
    checkIdentity(is_file($absolute),'uncommitted synthetic file is recorded for recovery');
    $recovery->cleanupRolledBackIdentityFiles($pdo);
    $recovery->finish('rolled_back_retained');
    checkIdentity(!is_file($absolute),'unlinked new file is removed after simulated rollback');
    exit;
}
if (($argv[1] ?? '') === 'guided') {
    guarded($pdo);
    $tag=bin2hex(random_bytes(6));
    $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,0,NOW())")
        ->execute(['Synthetic Correction Worker','identity-guided-'.$tag.'@example.test',password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
    $userId=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$userId]);
    $profileId=(int)$pdo->lastInsertId();
    $fixture=static function(string $name): array {
        $path=__DIR__.'/../assets/uploads/verifications/'.$name;
        if (!is_file($path) || !str_starts_with($name,'phase')) throw new RuntimeException('Synthetic fixture unavailable.');
        return ['name'=>'synthetic.png','tmp_name'=>$path,'error'=>UPLOAD_ERR_OK,'size'=>filesize($path),'type'=>'image/png'];
    };
    $uniqueReviewable=static function(): array {
        $source=imagecreatefrompng(__DIR__.'/../assets/uploads/verifications/phase2synthetic_clear.png');
        if (!$source) throw new RuntimeException('Synthetic clear fixture unavailable.');
        $path=tempnam(sys_get_temp_dir(),'fixitpro-id-');
        if ($path===false) throw new RuntimeException('Synthetic fixture storage unavailable.');
        $random=random_bytes(3);
        $color=imagecolorallocate($source,ord($random[0]),ord($random[1]),ord($random[2]));
        imagesetpixel($source,4,4,$color);
        if (!imagepng($source,$path)) throw new RuntimeException('Synthetic fixture could not be written.');
        imagedestroy($source);
        register_shutdown_function(static function() use($path): void { if (is_file($path)) @unlink($path); });
        return ['name'=>'synthetic.png','tmp_name'=>$path,'error'=>UPLOAD_ERR_OK,'size'=>filesize($path),'type'=>'image/png'];
    };
    $input=['identity_type'=>'Philippine National ID','capture_mode'=>'manual'];
    $dark=['identity_front'=>$uniqueReviewable(),'identity_selfie'=>$fixture('phase2synthetic_blank.png')];
    $clear=['identity_front'=>$fixture('phase2synthetic_clear.png'),'identity_selfie'=>$fixture('phase2synthetic_blank.png')];
    $precheck=static function(int $workerUserId,array $frontFile) use($pdo,$guidedBaseUrl,$uniqueReviewable): void {
        $nameQuery=$pdo->prepare('SELECT name FROM users WHERE id=?');
        $nameQuery->execute([$workerUserId]);
        $registeredName=(string)$nameQuery->fetchColumn();
        if ($registeredName==='') throw new RuntimeException('Synthetic worker unavailable for precheck.');
        $_SESSION['user_id']=$workerUserId;
        $_SESSION['user_role']='worker';
        $key=workerIdentityPrecheckAttemptKey($workerUserId,'front');
        $count=(int)($_SESSION['identity_precheck_attempts'][$key]['count']??0);
        $warmups=max(0,3-$count-1);
        $photos=[];
        for($i=0;$i<$warmups;$i++) $photos[]=$uniqueReviewable();
        $photos[]=$frontFile;
        $token=csrf();
        $sid=session_id();
        session_write_close();
        foreach($photos as $photo) {
            usleep(600000);
            $request=curl_init($guidedBaseUrl.'/api/validate_identity_precheck.php');
            curl_setopt_array($request,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,
                CURLOPT_COOKIE=>session_name().'='.$sid,CURLOPT_HTTPHEADER=>['X-CSRF-TOKEN: '.$token],
                CURLOPT_POSTFIELDS=>['csrf_token'=>$token,'document_type'=>'Philippine National ID',
                    'evidence_kind'=>'front','photo'=>new CURLFile($photo['tmp_name'],'image/png','synthetic.png')]]);
            $body=curl_exec($request);
            $status=curl_getinfo($request,CURLINFO_RESPONSE_CODE);
            curl_close($request);
            $response=is_string($body)?json_decode($body,true):null;
            if($status!==200 || !is_array($response) || empty($response['success']))
                throw new RuntimeException('Real precheck request failed in isolated test server (HTTP '.$status.').');
        }
        session_start();
        $result=$_SESSION['identity_precheck_results']['front']??null;
        if(!is_array($result) || empty($result['can_submit']) || !hash_equals($result['sha256']??'',hash_file('sha256',$frontFile['tmp_name'])))
            throw new RuntimeException('Real precheck did not bind an eligible exact-image result.');
    };
    $precheck($userId,$dark['identity_front']);
    $boundWorker=$_SESSION['identity_precheck_results']['front']['worker_id'];
    $_SESSION['identity_precheck_results']['front']['worker_id']=$userId+1;
    try { submitWorkerIdentityEvidence($pdo,$userId,$input,$dark); throw new RuntimeException('Different-worker precheck accepted.'); }
    catch (DomainException $error) { checkIdentity(true,'different-worker precheck is rejected before submission'); }
    $_SESSION['identity_precheck_results']['front']['worker_id']=$boundWorker;
    $firstId=submitWorkerIdentityEvidence($pdo,$userId,$input,$dark);
    $groupQuery=$pdo->prepare('SELECT submission_group FROM worker_verifications WHERE id=?');
    $groupQuery->execute([$firstId]);$oldGroup=$groupQuery->fetchColumn();
    $historyQuery=$pdo->prepare('SELECT status,recommendation,attempt_count,escalated_at,escalation_reason,attempt_logs_json
        FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?');
    $historyQuery->execute([$profileId,$oldGroup]);$history=$historyQuery->fetch(PDO::FETCH_ASSOC);
    $attemptLogs=is_array($history) ? json_decode((string)$history['attempt_logs_json'],true) : null;
    checkIdentity(($history['status']??'')==='ready_for_review' && ($history['recommendation']??'')==='review'
        && (int)($history['attempt_count']??0)===3 && !empty($history['escalated_at'])
        && trim((string)($history['escalation_reason']??''))!=='',
        'three failed OCR attempts persist escalation state and reason with the submitted evidence');
    checkIdentity(is_array($attemptLogs) && count($attemptLogs)===3
        && count(array_filter($attemptLogs,static function($log): bool {
            if (!is_array($log) || !is_string($log['image_path']??null)
                || !is_string($log['timestamp']??null) || !is_array($log['failed_checks']??null)
                || !is_string($log['ocr_text']??null)) return false;
            try { profileUploadFile($log['image_path'],'verifications'); return true; }
            catch (Throwable $error) { return false; }
        }))===3,
        'all three attempt photos, timestamps, OCR text, and failed checks persist for admin review');
    $screen=static function(int $workerProfileId,string $group) use($pdo): void {
        $query=$pdo->prepare('SELECT status,ocr_results FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?');
        $query->execute([$workerProfileId,$group]);
        $saved=$query->fetch(PDO::FETCH_ASSOC);
        $assessment=$saved ? (json_decode((string)$saved['ocr_results'],true)['automated_checks']??null) : null;
        checkIdentity(($saved['status']??'')==='ready_for_review' && is_array($assessment),'real precheck assessment saved with submission');
        checkIdentity(!runWorkerIdentityAutomatedChecks($pdo,$workerProfileId,$group),'repeated screening does not duplicate findings or notices');
    };
    $screen($profileId,$oldGroup);
    if (($argv[1] ?? '') === 'guided') {
        echo "Isolated OCR escalation integration completed.\n";
        exit;
    }
    $q=$pdo->prepare('SELECT status,ocr_results FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?');
    $q->execute([$profileId,$oldGroup]);$oldCheck=$q->fetch(PDO::FETCH_ASSOC);
    checkIdentity(workerIdentityCanReplace($oldCheck,0),'manual-review submission allows a correction');
    $precheck($userId,$clear['identity_front']);
    try { submitWorkerIdentityEvidence($pdo,$userId,$input,['identity_front'=>$clear['identity_front']]); throw new RuntimeException('Incomplete replacement accepted.'); }
    catch (RuntimeException $error) { if ($error->getMessage()==='Incomplete replacement accepted.') throw $error; }
    $q=$pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND submission_group=? AND status='pending'");
    $q->execute([$profileId,$oldGroup]);checkIdentity((int)$q->fetchColumn()===2,'invalid replacement leaves old group pending');
    try { submitWorkerIdentityEvidence($pdo,$userId,$input,$dark); throw new RuntimeException('Identical replacement accepted.'); }
    catch (DomainException $error) { if ($error->getMessage()==='Identical replacement accepted.') throw $error; }
    class GuidedFaultPDO extends PDO {
        public function prepare(string $query, array $options=[]): PDOStatement|false {
            if (str_contains($query,'INSERT INTO notifications')) throw new PDOException('Synthetic notification failure');
            return parent::prepare($query,$options);
        }
    }
    $fault=new GuidedFaultPDO('mysql:host=127.0.0.1;port=3307;dbname='.$name.';charset=utf8mb4',DB_USER,DB_PASS,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    guarded($fault);
    $beforeFiles=glob(__DIR__.'/../assets/uploads/verifications/[a-f0-9]*.png') ?: [];
    try { submitWorkerIdentityEvidence($fault,$userId,$input,$clear); throw new RuntimeException('Dependent write failure was ignored.'); }
    catch (PDOException $error) { checkIdentity(true,'dependent notification failure rolls replacement back'); }
    $afterFiles=glob(__DIR__.'/../assets/uploads/verifications/[a-f0-9]*.png') ?: [];
    checkIdentity(count($beforeFiles)===count($afterFiles),'new files are removed after dependent write rollback');
    $q=$pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND status='pending'");
    $q->execute([$profileId]);checkIdentity((int)$q->fetchColumn()===2,'failed replacement leaves original group pending');
    guarded($pdo);
    $secondId=submitWorkerIdentityEvidence($pdo,$userId,$input,$clear);
    $groupQuery->execute([$secondId]);$newGroup=$groupQuery->fetchColumn();
    $q=$pdo->prepare('SELECT status,reviewed_by,reviewed_at FROM worker_verifications WHERE worker_id=? AND submission_group=?');
    $q->execute([$profileId,$oldGroup]);$archived=$q->fetchAll(PDO::FETCH_ASSOC);
    checkIdentity(count($archived)===2 && count(array_filter($archived,static fn($row)=>$row['status']==='archived' && $row['reviewed_by']===null && $row['reviewed_at']===null))===2,
        'worker replacement archives only old pending evidence without administrator attribution');
    $q=$pdo->prepare('SELECT COUNT(*) FROM worker_identity_precheck_events e JOIN worker_identity_prechecks p ON p.id=e.precheck_id WHERE p.worker_id=? AND p.submission_group=? AND e.new_status=\'worker_replaced\'');
    $q->execute([$profileId,$oldGroup]);checkIdentity((int)$q->fetchColumn()===1,'worker replacement has one distinct audit event');
    $q=$pdo->prepare('SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND submission_group=? AND status=\'pending\'');
    $q->execute([$profileId,$newGroup]);checkIdentity((int)$q->fetchColumn()===2,'replacement creates one complete new pending group');
    $q=$pdo->prepare('SELECT ocr_results FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?');
    $q->execute([$profileId,$oldGroup]);checkIdentity($q->fetchColumn()===$oldCheck['ocr_results'],'old OCR findings are preserved');
    $q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND title=\'Identity Photos Updated\'');
    $q->execute([$userId]);checkIdentity((int)$q->fetchColumn()===1,'one replacement notification');
    try { submitWorkerIdentityEvidence($pdo,$userId,$input,$clear); throw new RuntimeException('Duplicate replacement accepted.'); }
    catch (DomainException $error) { if ($error->getMessage()==='Duplicate replacement accepted.') throw $error; }
    $q=$pdo->prepare('SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND status=\'pending\'');
    $q->execute([$profileId]);checkIdentity((int)$q->fetchColumn()===2,'retry does not archive or duplicate current group');
    guarded($pdo);
    $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,email_verified_at) VALUES (?,?,?,'admin',1,NOW())")
        ->execute(['Synthetic Correction Admin','identity-guided-admin-'.$tag.'@example.test',password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
    $adminId=(int)$pdo->lastInsertId();
    $_SESSION['user_id']=$adminId;$_SESSION['user_role']='admin';
    try { moderateWorkerSubmission($pdo,$adminId,'verification',$firstId,'approve',''); throw new RuntimeException('Superseded group approved.'); }
    catch (DomainException $error) { if ($error->getMessage()==='Superseded group approved.') throw $error; }
    checkIdentity(true,'administrator cannot approve superseded group');
    guarded($pdo);
    moderateWorkerSubmission($pdo,$adminId,'verification',$secondId,'approve','');
    $q=$pdo->prepare('SELECT is_verified FROM users WHERE id=?');$q->execute([$userId]);
    checkIdentity((int)$q->fetchColumn()===1,'administrator can approve complete corrected group');
    $q=$pdo->prepare('SELECT status FROM worker_verifications WHERE worker_id=? AND submission_group=?');
    $q->execute([$profileId,$oldGroup]);checkIdentity(count(array_filter($q->fetchAll(PDO::FETCH_COLUMN),static fn($status)=>$status==='archived'))===2,'approval preserves archived history');
    checkIdentity(workerIdentityCorrectionRounds($pdo,$profileId)===0,'administrator decision ends the prior correction round');
    guarded($pdo);
    $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,0,NOW())")
        ->execute(['Synthetic Limited Worker','identity-limited-'.$tag.'@example.test',password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
    $limitedUser=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$limitedUser]);
    $limitedProfile=(int)$pdo->lastInsertId();
    $limitedDark=['identity_front'=>$uniqueReviewable(),'identity_selfie'=>$fixture('phase2synthetic_blank.png')];
    $precheck($limitedUser,$limitedDark['identity_front']);
    $limitedId=submitWorkerIdentityEvidence($pdo,$limitedUser,$input,$limitedDark);
    $groupQuery->execute([$limitedId]);$limitedGroup=$groupQuery->fetchColumn();
    foreach ([$clear,$limitedDark] as $nextFiles) {
        $screen($limitedProfile,$limitedGroup);
        $precheck($limitedUser,$nextFiles['identity_front']);
        $limitedId=submitWorkerIdentityEvidence($pdo,$limitedUser,$input,$nextFiles);
        $groupQuery->execute([$limitedId]);$limitedGroup=$groupQuery->fetchColumn();
    }
    $screen($limitedProfile,$limitedGroup);
    $q=$pdo->prepare('SELECT status,ocr_results FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?');
    $q->execute([$limitedProfile,$limitedGroup]);$limitedCheck=$q->fetch(PDO::FETCH_ASSOC);
    $limitedAssessment=json_decode($limitedCheck['ocr_results'],true)['automated_checks'];
    checkIdentity(workerIdentityCorrectionRounds($pdo,$limitedProfile)===2,'two worker correction events retained');
    checkIdentity($limitedCheck['status']==='ready_for_review' && $limitedAssessment['recommendation']==='needs_manual_review',
        'third inconclusive image remains for manual review');
    checkIdentity(!workerIdentityCanReplace($limitedCheck,2),'worker cannot start a third automatic correction round');
    try { submitWorkerIdentityEvidence($pdo,$limitedUser,$input,$clear); throw new RuntimeException('Third correction accepted.'); }
    catch (DomainException $error) { if ($error->getMessage()==='Third correction accepted.') throw $error; }
    $q=$pdo->prepare("SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND status='pending'");
    $q->execute([$limitedProfile]);checkIdentity((int)$q->fetchColumn()===2,'manual escalation preserves current evidence');
    $q=$pdo->prepare('SELECT is_verified FROM users WHERE id=?');$q->execute([$limitedUser]);
    checkIdentity((int)$q->fetchColumn()===0,'automated checks never verify the worker');
    exit;
}
if (($argv[1] ?? '') === 'resubmission') {
    guarded($pdo);
    $source=$pdo->query("SELECT wp.id FROM worker_profiles wp JOIN users u ON u.id=wp.user_id WHERE u.email LIKE 'identity-phase1-worker-%@example.test' ORDER BY u.id DESC LIMIT 1")->fetchColumn();
    if (!$source) throw new RuntimeException('Synthetic image fixture is unavailable.');
    $q=$pdo->prepare("SELECT evidence_kind,file_path FROM worker_verifications WHERE worker_id=? AND evidence_kind IS NOT NULL ORDER BY id");
    $q->execute([$source]);$files=[];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $absolute=realpath(__DIR__.'/../'.$row['file_path']);
        if (!$absolute) throw new RuntimeException('Synthetic image fixture is missing.');
        $files['identity_'.$row['evidence_kind']]=['name'=>'synthetic.png','tmp_name'=>$absolute,'error'=>UPLOAD_ERR_OK,
            'size'=>filesize($absolute),'type'=>'image/png'];
    }
    if (count($files)!==3) throw new RuntimeException('Synthetic image fixture is incomplete.');
    $tag=bin2hex(random_bytes(5));
    guarded($pdo);
    $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,email_verified_at) VALUES (?,?,?,'worker',1,NOW())")
        ->execute(['Synthetic Resubmission Worker','identity-phase1-resubmit-'.$tag.'@example.test',password_hash('Synthetic-Only-4',PASSWORD_DEFAULT)]);
    $userId=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$userId]);
    $profileId=(int)$pdo->lastInsertId();
    $input=['identity_type'=>'Philippine National ID','capture_mode'=>'manual'];
    try { submitWorkerIdentityEvidence($pdo,$userId,$input,array_diff_key($files,['identity_selfie'=>true])); throw new RuntimeException('Incomplete upload accepted.'); }
    catch (RuntimeException $expected) { if ($expected->getMessage()==='Incomplete upload accepted.') throw $expected; }
    $q=$pdo->prepare('SELECT COUNT(*) FROM worker_verifications WHERE worker_id=?');$q->execute([$profileId]);
    checkIdentity((int)$q->fetchColumn()===0,'incomplete submission creates no evidence rows');
    guarded($pdo);
    submitWorkerIdentityEvidence($pdo,$userId,$input,$files);
    $q->execute([$profileId]);checkIdentity((int)$q->fetchColumn()===2,'complete resubmission stores two evidence rows');
    try { guarded($pdo); submitWorkerIdentityEvidence($pdo,$userId,$input,$files); throw new RuntimeException('Duplicate pending submission accepted.'); }
    catch (DomainException $expected) { checkIdentity(true,'duplicate pending submission rejected'); }
    $q->execute([$profileId]);checkIdentity((int)$q->fetchColumn()===2,'duplicate attempt preserves original evidence group');
    exit;
}
guarded($pdo);
$tables=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('worker_identity_prechecks','worker_identity_precheck_events')")->fetchColumn();
if ((int)$tables!==2) throw new RuntimeException('Fresh installer schema is incomplete.');
// Rehearse the upgrade from the canonical schema with only the two new empty tables removed.
foreach (['worker_identity_precheck_events','worker_identity_prechecks'] as $table) {
    guarded($pdo);
    if ((int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn()!==0) throw new RuntimeException('Refusing nonempty table.');
    $pdo->exec("DROP TABLE `$table`");
}
guarded($pdo);
$tag=bin2hex(random_bytes(5));
$pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,1,NOW())")
    ->execute(['Synthetic Legacy Approved','identity-phase1-legacy-'.$tag.'@example.test',password_hash('Synthetic-Only-1',PASSWORD_DEFAULT)]);
$legacyUser=(int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$legacyUser]);
$legacyProfile=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,status) VALUES (?,'Legacy ID','assets/uploads/verifications/synthetic-legacy.png','approved')")
    ->execute([$legacyProfile]);
$legacyId=(int)$pdo->lastInsertId();
$before=$pdo->query('SELECT COUNT(*) FROM worker_verifications')->fetchColumn();
guarded($pdo);
$sql=file_get_contents(__DIR__.'/../db/migration_worker_identity_prechecks.sql');
if (preg_match('/(?:^|;)\s*(?:DROP|DELETE|TRUNCATE|USE|ALTER)\b/im',$sql)) throw new RuntimeException('Unexpected migration statement.');
$pdo->exec($sql);
checkIdentity((int)$pdo->query('SELECT COUNT(*) FROM worker_verifications')->fetchColumn()===(int)$before,'migration preserves historical verification rows');
$q=$pdo->prepare('SELECT is_verified FROM users WHERE id=?');$q->execute([$legacyUser]);
checkIdentity((int)$q->fetchColumn()===1,'previously approved worker remains verified');
$q=$pdo->prepare('SELECT status FROM worker_verifications WHERE id=?');$q->execute([$legacyId]);
checkIdentity($q->fetchColumn()==='approved','legacy approval status retained');
$pdo->exec($sql);
checkIdentity((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('worker_identity_prechecks','worker_identity_precheck_events')")->fetchColumn()===2,'migration reapplication preserves table definitions');

$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/lXcAAAAASUVORK5CYII=',true);
if ($png===false) throw new RuntimeException('Synthetic image unavailable.');
$paths=[];
foreach (['front','selfie'] as $kind) {
    $relative='assets/uploads/verifications/phase1synthetic'.bin2hex(random_bytes(10)).'.png';
    $absolute=__DIR__.'/../'.$relative;
    if (file_put_contents($absolute,$png)!==strlen($png)) throw new RuntimeException('Synthetic image could not be created.');
    $paths[$kind]=$relative;
}
guarded($pdo);
$account=registerVerifiedAccount($pdo,[
    'name'=>'Synthetic Identity Worker','email'=>'identity-phase1-worker-'.$tag.'@example.test',
    'password'=>password_hash('Synthetic-Only-2',PASSWORD_DEFAULT),'role'=>'worker','phone'=>'09123456789',
    'identity_type'=>'Philippine National ID','identity_evidence'=>$paths,'capture_method'=>'manual_upload',
]);
$workerId=(int)$account['id'];
$q=$pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=?');$q->execute([$workerId]);$workerProfile=(int)$q->fetchColumn();
$q=$pdo->prepare('SELECT submission_group,evidence_kind,status FROM worker_verifications WHERE worker_id=? ORDER BY id');$q->execute([$workerProfile]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
checkIdentity(count($rows)===2 && array_column($rows,'evidence_kind')===['front','selfie']
    && count(array_unique(array_column($rows,'submission_group')) )===1,'registration stores one complete pending identity group');
$group=$rows[0]['submission_group'];
$q=$pdo->prepare('SELECT is_verified FROM users WHERE id=?');$q->execute([$workerId]);
checkIdentity((int)$q->fetchColumn()===0,'registration does not self-approve worker');
guarded($pdo);
recordWorkerIdentityPrecheck($pdo,$workerProfile,$group,'processing');
$findings=['image_quality_results'=>['front'=>'reviewed','back'=>'reviewed','selfie'=>'reviewed'],
    'ocr_results'=>['outcome'=>'unavailable'], 'name_comparison'=>'inconclusive',
    'possible_duplicate'=>false,'authenticity_status'=>'unverified','recommendation'=>'review'];
recordWorkerIdentityPrecheck($pdo,$workerProfile,$group,'ready_for_review',$findings);
$q=$pdo->prepare('SELECT status,authenticity_status FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?');
$q->execute([$workerProfile,$group]);$assessment=$q->fetch();
checkIdentity($assessment['status']==='ready_for_review' && $assessment['authenticity_status']==='unverified','advisory state persists without authenticity claim');
$q=$pdo->prepare('SELECT is_verified FROM users WHERE id=?');$q->execute([$workerId]);
checkIdentity((int)$q->fetchColumn()===0,'precheck cannot grant Verified status');
$q=$pdo->prepare('SELECT COUNT(*) FROM worker_identity_precheck_events WHERE precheck_id=(SELECT id FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?)');
$q->execute([$workerProfile,$group]);$eventCount=(int)$q->fetchColumn();
checkIdentity($eventCount===2,'precheck event history records both transitions');
try { guarded($pdo); recordWorkerIdentityPrecheck($pdo,$workerProfile,$group,'processing'); throw new RuntimeException('Repeated transition accepted.'); }
catch (DomainException $expected) { checkIdentity(true,'repeated transition rejected'); }
$q->execute([$workerProfile,$group]);checkIdentity((int)$q->fetchColumn()===$eventCount,'rejected transition rolls back event write');

guarded($pdo);
$pdo->prepare("INSERT INTO users(name,email,password,role,is_active,email_verified_at) VALUES (?,?,?,'admin',1,NOW())")
    ->execute(['Synthetic Admin','identity-phase1-admin-'.$tag.'@example.test',password_hash('Synthetic-Only-3',PASSWORD_DEFAULT)]);
$adminId=(int)$pdo->lastInsertId();
$q=$pdo->prepare('SELECT id FROM worker_verifications WHERE worker_id=? ORDER BY id LIMIT 1');$q->execute([$workerProfile]);$evidenceId=(int)$q->fetchColumn();
$_SESSION['user_id']=$workerId;$_SESSION['user_role']='worker';
try { guarded($pdo); moderateWorkerSubmission($pdo,$adminId,'verification',$evidenceId,'approve',''); throw new RuntimeException('Worker approved own verification.'); }
catch (DomainException $expected) { checkIdentity(true,'worker cannot invoke administrator approval'); }
$q=$pdo->prepare('SELECT is_verified FROM users WHERE id=?');$q->execute([$workerId]);
checkIdentity((int)$q->fetchColumn()===0,'unauthorized attempt leaves worker unverified');
$_SESSION['user_id']=$adminId;$_SESSION['user_role']='admin';
guarded($pdo);
moderateWorkerSubmission($pdo,$adminId,'verification',$evidenceId,'approve','');
$q->execute([$workerId]);checkIdentity((int)$q->fetchColumn()===1,'authorized administrator approves complete group');
$q=$pdo->prepare('SELECT COUNT(*) FROM worker_verifications WHERE worker_id=? AND status=\'approved\'');$q->execute([$workerProfile]);
checkIdentity((int)$q->fetchColumn()===3,'approval updates the complete group');
checkIdentity((int)$pdo->query('SELECT COUNT(*) FROM admin_audit_log')->fetchColumn()>=1,'administrator decision has audit entry');
try { guarded($pdo); moderateWorkerSubmission($pdo,$adminId,'verification',$evidenceId,'approve',''); throw new RuntimeException('Repeated approval accepted.'); }
catch (DomainException $expected) { checkIdentity(true,'repeated administrator approval rejected'); }
echo "Integration verification completed in isolated test schema.\n";
