<?php
declare(strict_types=1);
require __DIR__.'/test_guard.php';
if(session_status()===PHP_SESSION_NONE)session_set_save_handler(fn()=>true,fn()=>true,fn()=>'',fn()=>true,fn()=>true,fn()=>0);
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static function(){throw new RuntimeException('Unexpected mail');};
require_once __DIR__.'/../includes/classes/WorkerSpecificServiceManagement.php';
$p=getDB();if($p->query('SELECT DATABASE()')->fetchColumn()!=='skilledworker_backupdb_test'||(int)$p->query('SELECT @@port')->fetchColumn()!==3307)throw new RuntimeException('Isolation');
$p->exec("SET time_zone='+08:00'");$m=new WorkerSpecificServiceManagement($p);$count=0;$ids=[];$workers=[];$certs=[];
if(($argv[1]??'')==='render'){
    $_SESSION=['user_id'=>(int)$argv[2],'user_role'=>$argv[3]];$_SERVER['REQUEST_METHOD']='GET';$_SERVER['SCRIPT_NAME']='/worker/profile.php';$_SERVER['REQUEST_URI']='/worker/profile.php?specific_services=1';
    $p->exec('SET TRANSACTION READ ONLY');$p->beginTransaction();
    if($argv[4]==='document'){
        $_GET=['type'=>'certification','id'=>$argv[5]];$_SERVER['REQUEST_URI']='/api/serve_document.php';
        register_shutdown_function(static function(){echo '|HTTP_STATUS='.http_response_code();});
        require __DIR__.'/../api/serve_document.php';exit;
    }
    if($argv[4]==='discover'){require __DIR__.'/../customer/discover.php';$p->rollBack();exit;}
    $specificServiceMode=$argv[4];require __DIR__.'/../includes/specific_service_management_page.php';$p->rollBack();exit;
}
function check2b(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException('FAIL: '.$label);++$count;echo 'PASS: '.$label."\n";}
function reject2b(callable $fn,string $label):void{try{$fn();}catch(DomainException $e){check2b(true,$label);return;}throw new RuntimeException('FAIL: accepted '.$label);}
function login2b(int $id,string $role):void{$_SESSION=['user_id'=>$id,'user_role'=>$role];}
function render2b(int $id,string $role,string $mode,int $cert=0):string{
    $proc=proc_open([PHP_BINARY,__FILE__,'render',(string)$id,$role,$mode,(string)$cert],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc))throw new RuntimeException('Could not start isolated render');fclose($pipes[0]);$html=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);if($exit!==0||$error!=='')throw new RuntimeException('Isolated render failed: '.$error);return $html;
}
function rows2b(PDO $p):array{$out=[];foreach($p->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t){$rows=$p->query("SELECT * FROM `$t`")->fetchAll();$h=array_map(fn($r)=>hash('sha256',serialize($r)),$rows);sort($h);$out[$t]=hash('sha256',serialize($h));}ksort($out);return $out;}
$before=rows2b($p);$original=$p->query("SELECT * FROM service_catalog WHERE qualification_class='practical_experience' AND is_active=1 AND available_for_new_bookings=1 ORDER BY id LIMIT 1")->fetch();if(!$original)throw new RuntimeException('No currently available practical-experience service exists in the test catalog.');$sid=(int)$original['id'];$techStmt=$p->prepare("SELECT * FROM service_catalog WHERE qualification_class='practical_experience' AND category_id<>? AND is_active=1 AND available_for_new_bookings=1 ORDER BY id LIMIT 1");$techStmt->execute([(int)$original['category_id']]);$techService=$techStmt->fetch();if(!$techService)throw new RuntimeException('No second practical-experience category is available in the test catalog.');$tech=(int)$techService['id'];$availableCatalogCount=(int)$p->query('SELECT COUNT(*) FROM service_catalog WHERE is_active=1 AND available_for_new_bookings=1')->fetchColumn();
$dev=new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname=skilledworker_backupdb',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$dev->exec('SET TRANSACTION READ ONLY');$dev->beginTransaction();$devBefore=rows2b($dev);$dev->rollBack();
try{
    foreach(['admin','worker','worker','customer'] as $role){$p->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?, ?,1,1,NOW())')->execute(['Synthetic Phase2B',bin2hex(random_bytes(12)).'@example.test','disabled',$role]);$ids[]=(int)$p->lastInsertId();}
    [$admin,$uid,$other,$customer]=$ids;
    foreach([$uid,$other] as $id){$p->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$id]);$workers[]=(int)$p->lastInsertId();}
    [$wid,$otherWid]=$workers;
    foreach([$wid,$otherWid] as $id){$p->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,requires_expiry_date,issued_date,expiry_date) VALUES (?,'Synthetic reference evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),1,CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")->execute([$id,$admin]);$certs[]=(int)$p->lastInsertId();}
    $cert=$certs[0];$input=['starting_price'=>number_format((float)$original['reference_price_lower'],2,'.',''),'starting_price_unit'=>(string)$original['reference_price_unit'],'evidence_summary'=>'Documented relevant practical work and independent reference.','credentials'=>[$cert],'approval_status'=>'approved','reviewed_by'=>$admin];$techInput=array_replace($input,['starting_price'=>number_format((float)$techService['reference_price_lower'],2,'.',''),'starting_price_unit'=>(string)$techService['reference_price_unit']]);
    login2b($uid,'worker');
    $sameCategoryStmt=$p->prepare('SELECT id FROM service_catalog WHERE category_id=(SELECT category_id FROM service_catalog WHERE id=?) AND id<>? AND is_active=1 AND available_for_new_bookings=1 ORDER BY id LIMIT 1');
    $sameCategoryStmt->execute([$sid,$sid]);$sameCategoryService=(int)$sameCategoryStmt->fetchColumn();
    if(!$sameCategoryService)throw new RuntimeException('No second current service exists in the fixture service category.');
    check2b($m->assertSingleCategory([$sid,$sameCategoryService])===(int)$p->query('SELECT category_id FROM service_catalog WHERE id='.$sid)->fetchColumn(),'Multiple service applications can be submitted within one category');
    reject2b(fn()=>$m->assertSingleCategory([$sid,$tech]),'A single application submission cannot mix service categories');
    $p->prepare("INSERT INTO worker_services(worker_id,category_id,status,hourly_rate) VALUES (?,3,'eligible',500)")->execute([$wid]);
    check2b(!$m->eligibility($wid,$sid)['eligible'],'Legacy category approval does not grant individual eligibility');
    reject2b(fn()=>$m->submit($uid,$sid,array_replace($input,['credentials'=>[$certs[1]]])),'Cross-worker credential linkage rejected');
    foreach(['0','-1','1.234','1e3','NaN','100000000',''] as $price)reject2b(fn()=>$m->submit($uid,$sid,array_replace($input,['starting_price'=>$price])),'Invalid worker price rejected: '.$price);
    $m->submit($uid,$sid,$input);check2b($p->query('SELECT approval_status FROM worker_specific_services WHERE worker_id='.$wid)->fetchColumn()==='pending_review','Valid application submitted; administrator fields ignored');
    reject2b(fn()=>$m->submit($uid,$sid,$input),'Duplicate pending application rejected');
    reject2b(fn()=>$m->activate($uid,$sid,true),'Pending application cannot activate');
    reject2b(fn()=>$m->review($uid,$wid,$sid,'approved','Self approval',[$cert=>'Self relevance']),'Worker cannot review own application');
    login2b($customer,'customer');reject2b(fn()=>$m->review($customer,$wid,$sid,'approved','Unauthorized',[$cert=>'Invalid']),'Customer cannot review');reject2b(fn()=>$m->submit($uid,$sid,$input),'Actor cannot alter another worker');
    login2b($admin,'admin');
    reject2b(fn()=>$m->review($admin,$wid,$sid,'approved','No relevance',[]),'Unsupported relevance cannot establish eligibility');
    foreach(["status='pending'","status='archived'","status='rejected'","expiry_date=CURRENT_DATE - INTERVAL 1 DAY","issued_date=CURRENT_DATE + INTERVAL 1 DAY","category_id=2"] as $change){
        $p->exec("UPDATE worker_certifications SET $change WHERE id=$cert");reject2b(fn()=>$m->review($admin,$wid,$sid,'approved','Review attempted',[$cert=>'Relevant reference']),'Invalid evidence cannot establish approval: '.$change);
        $p->exec("UPDATE worker_certifications SET status='approved',category_id=NULL,expiry_date=CURRENT_DATE + INTERVAL 1 YEAR,issued_date=CURRENT_DATE - INTERVAL 1 DAY WHERE id=$cert");
    }
    $m->review($admin,$wid,$sid,'rejected','Provide a reference explaining the cleaning work.',[]);
    check2b($p->query('SELECT approval_status FROM worker_specific_services WHERE worker_id='.$wid)->fetchColumn()==='rejected','Rejection and reason stored');
    login2b($uid,'worker');$m->submit($uid,$sid,$input);
    login2b($admin,'admin');$m->review($admin,$wid,$sid,'approved','Verified independent reference describes cleaning work.',[$cert=>'Reference documents the relevant cleaning tasks.']);
    check2b($m->eligibility($wid,$sid,false)['eligible'],'Practical evidence accepted without TESDA after correction and review');
    check2b(!$m->eligibility($wid,$sid)['eligible'],'Approval alone does not activate service');
    login2b($uid,'worker');$m->activate($uid,$sid,true);check2b($m->eligibility($wid,$sid)['eligible'],'Approved worker can activate service');
    check2b($p->query('SELECT starting_price FROM worker_specific_services WHERE worker_id='.$wid)->fetchColumn()===$input['starting_price'],'Resubmitted starting price remains within the catalog range');
    $m->activate($uid,$sid,false);check2b(!$m->eligibility($wid,$sid)['eligible'],'Worker can deactivate');$m->activate($uid,$sid,true);
    $p->exec("UPDATE worker_certifications SET cert_name='Changed qualification' WHERE id=$cert");check2b(!$m->eligibility($wid,$sid)['eligible'],'Material credential change invalidates reviewed evidence immediately');
    $p->exec("UPDATE worker_certifications SET cert_name='Synthetic reference evidence' WHERE id=$cert");
    $p->exec("UPDATE worker_certifications SET expiry_date=CURRENT_DATE - INTERVAL 1 DAY WHERE id=$cert");check2b(!$m->eligibility($wid,$sid)['eligible'],'Expired credential blocks runtime eligibility without scheduler');check2b(count($m->restrictions())>=1,'Read-only monitoring identifies affected service');
    $p->exec("UPDATE worker_certifications SET expiry_date=CURRENT_DATE + INTERVAL 1 YEAR WHERE id=$cert");
    $p->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,requires_expiry_date) VALUES (?,'Synthetic independent technical evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),0)")->execute([$wid,$admin]);$technicalCert=(int)$p->lastInsertId();
    $m->submit($uid,$tech,array_replace($techInput,['credentials'=>[$technicalCert]]));login2b($admin,'admin');reject2b(fn()=>$m->review($admin,$wid,$tech,'approved','Unsupported practical claim',[]),'Practical evidence requires documented relevance');$m->review($admin,$wid,$tech,'approved','Verified documented practical evidence.',[$technicalCert=>'Document demonstrates relevant service methods and safety.']);check2b($m->eligibility($wid,$tech,false)['eligible'],'Reviewed evidence supported for a second service');
    $p->exec("UPDATE worker_certifications SET expiry_date=CURRENT_DATE - INTERVAL 1 DAY WHERE id=$cert");check2b(!$m->eligibility($wid,$sid,false)['eligible']&&$m->eligibility($wid,$tech,false)['eligible'],'Expired evidence restricts only services dependent on that evidence');$p->exec("UPDATE worker_certifications SET expiry_date=CURRENT_DATE + INTERVAL 1 YEAR WHERE id=$cert");
    $p->prepare("INSERT INTO worker_certifications(worker_id,category_id,cert_name,issuing_body,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date,requires_expiry_date) VALUES (?,1,'Plumbing NC II','TESDA','synthetic:no-file','tesda_nc2','approved',?,NOW(),CURRENT_DATE,CURRENT_DATE + INTERVAL 1 YEAR,1)")->execute([$wid,$admin]);$plumbNc2=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO worker_certifications(worker_id,category_id,cert_name,issuing_body,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date,requires_expiry_date) VALUES (?,1,'Registered Master Plumber','PRC','synthetic:no-file','prc_license','approved',?,NOW(),CURRENT_DATE,CURRENT_DATE + INTERVAL 1 YEAR,1)")->execute([$wid,$admin]);$plumbPrc=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO worker_certifications(worker_id,category_id,cert_name,issuing_body,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date,requires_expiry_date) VALUES (?,2,'EIM NC II','TESDA','synthetic:no-file','tesda_nc2','approved',?,NOW(),CURRENT_DATE,CURRENT_DATE + INTERVAL 1 YEAR,1)")->execute([$wid,$admin]);$eimNc2=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO worker_certifications(worker_id,category_id,cert_name,issuing_body,file_path,credential_type,status,reviewed_by,reviewed_at,issued_date,expiry_date,requires_expiry_date) VALUES (?,2,'Registered Master Electrician','PRC','synthetic:no-file','prc_license','approved',?,NOW(),CURRENT_DATE,CURRENT_DATE + INTERVAL 1 YEAR,1)")->execute([$wid,$admin]);$eimPrc=(int)$p->lastInsertId();
    foreach($p->query("SELECT id,category_id FROM service_catalog WHERE qualification_class='professional_authorization'")->fetchAll(PDO::FETCH_ASSOC) as $regRow){$regulated=(int)$regRow['id'];$regCreds=(int)$regRow['category_id']===1?[$plumbNc2,$plumbPrc]:[$eimNc2,$eimPrc];login2b($uid,'worker');reject2b(fn()=>$m->submit($uid,$regulated,$input),'Generic credential rejected for regulated service: '.$regulated);$m->submit($uid,$regulated,array_replace($input,['credentials'=>$regCreds]));login2b($admin,'admin');reject2b(fn()=>$m->review($admin,$wid,$regulated,'approved','Attempted legal bypass',[$regCreds[0]=>'Technical competency',$regCreds[1]=>'PRC authorization']),'Regulated service remains blocked: '.$regulated);}
    foreach($p->query("SELECT * FROM service_catalog WHERE qualification_class='technical_competency' AND category_id IN (1,2) AND is_active=1 AND available_for_new_bookings=1")->fetchAll(PDO::FETCH_ASSOC) as $regRow){$regulated=(int)$regRow['id'];$wrongCreds=(int)$regRow['category_id']===1?[$eimNc2]:[$plumbNc2];$serviceInput=array_replace($input,['starting_price'=>number_format((float)$regRow['reference_price_lower'],2,'.',''),'starting_price_unit'=>(string)$regRow['reference_price_unit']]);login2b($uid,'worker');reject2b(fn()=>$m->submit($uid,$regulated,$serviceInput),'Generic credential rejected for TESDA trade service: '.$regulated);reject2b(fn()=>$m->submit($uid,$regulated,array_replace($serviceInput,['credentials'=>$wrongCreds])),'Cross-trade TESDA credential rejected for service: '.$regulated);}
    login2b($admin,'admin');
    $ref=['reference_status'=>'preliminary_unvalidated','reference_price_lower'=>'100.25','reference_price_upper'=>'200.75','reference_price_unit'=>(string)$original['reference_price_unit'],'reference_source'=>'Synthetic research test only','reference_researched_at'=>date('Y-m-d')];
    reject2b(fn()=>$m->reference($admin,$sid,array_replace($ref,['reference_price_upper'=>'50'])),'Invalid advisory range rejected');
    $m->reference($admin,$sid,['reference_price_lower'=>'100.25','reference_price_upper'=>'200.75']);
    check2b($p->query("SELECT reference_status FROM service_catalog WHERE id=$sid")->fetchColumn()==='validated','Admin can directly publish validated min/max price range');
    $m->reference($admin,$sid,$ref);check2b($p->query('SELECT reference_price_lower FROM service_catalog WHERE id='.$sid)->fetchColumn()==='100.25','Reference research saved with fixed precision');
    $m->reference($admin,$sid,['reference_status'=>'pending_reference']);check2b($p->query('SELECT reference_price_lower FROM service_catalog WHERE id='.$sid)->fetchColumn()===null,'Unknown reference remains NULL');
    login2b($uid,'worker');reject2b(fn()=>$m->reference($uid,$sid,$ref),'Worker cannot change administrator reference fields');
    login2b($admin,'admin');$m->review($admin,$wid,$sid,'suspended','Evidence requires renewed review.',[]);check2b(!$m->eligibility($wid,$sid)['eligible'],'Administrator restriction blocks approved service');
    check2b((int)$p->query('SELECT COUNT(*) FROM admin_audit_log WHERE admin_id='.$admin)->fetchColumn()>=6,'Decisions and reference edits recorded in existing audit log');
    check2b((int)$p->query('SELECT COUNT(*) FROM notifications WHERE user_id='.$uid)->fetchColumn()===4,'Approval, rejection and restriction notifications generated');
    check2b((int)$p->query('SELECT COUNT(*) FROM worker_services WHERE worker_id='.$wid)->fetchColumn()===1,'Individual approvals do not create category approvals');
    $html=render2b($uid,'worker','worker');
    $appliedServiceCount=(int)$p->query('SELECT COUNT(*) FROM worker_specific_services ws JOIN service_catalog s ON s.id=ws.service_id JOIN categories c ON c.id=s.category_id WHERE ws.worker_id='.$wid.' AND c.is_active=1')->fetchColumn();
    $activeCategoryCount=(int)$p->query('SELECT COUNT(*) FROM categories WHERE is_active=1')->fetchColumn();
    check2b(substr_count($html,'class="card spec-applied-service"')===$appliedServiceCount&&!str_contains($html,'data-spec-applied="0"'),'Worker directory contains applied services only');
    check2b(substr_count($html,'class="wizard-category-card"')===$activeCategoryCount&&str_contains($html,'id="serviceApplicationBuilder"')&&str_contains($html,'name="service_ids[]"'),'Application wizard starts with category cards and filters service choices by category');
    check2b(preg_match('/id="wizardStep1"[^>]*data-wizard-step="1"/',$html)===1&&preg_match('/id="wizardStep2"[^>]*hidden/',$html)===1&&preg_match('/id="wizardStep3"[^>]*hidden/',$html)===1,'Initial wizard state keeps requirements, services, rates and evidence concealed');
    check2b(str_contains($html,'Choose a category')&&str_contains($html,'Supporting credentials and certificates')&&str_contains($html,'rows="3"'),'Wizard reveals category requirements, shared credentials, and compact per-service evidence');
    check2b(str_contains($html,'name="csrf_token"')&&str_contains($html,'Approved Labor Range:')&&str_contains($html,'Starting Price unavailable — administrator range pending'),'Rendered forms include CSRF protection and mandatory range copy');
    $html=render2b($admin,'admin','review');check2b(str_contains($html,'Record service decision')&&str_contains($html,'api/serve_document.php?type=certification'),'Admin page renders decisions and protected evidence links');
    $html=render2b($admin,'admin','references');check2b(substr_count($html,'Save reference research')===$availableCatalogCount,'Administrator reference management renders all currently bookable services');
    $denied=render2b($other,'worker','document',$cert);check2b(str_contains($denied,'Access denied.')&&str_contains($denied,'HTTP_STATUS=403'),'Actual document endpoint rejects cross-worker access before reading files');
    if(function_exists('phase2cChecks'))phase2cChecks($p,$m,$uid,$wid,$sid,$tech,$cert,$customer);
}finally{
    if($p->inTransaction())$p->rollBack();$p->beginTransaction();
    foreach($workers as $id){$p->prepare('DELETE FROM worker_specific_service_credentials WHERE worker_id=?')->execute([$id]);$p->prepare('DELETE FROM worker_specific_services WHERE worker_id=?')->execute([$id]);$p->prepare('DELETE FROM worker_certifications WHERE worker_id=?')->execute([$id]);$p->prepare('DELETE FROM worker_services WHERE worker_id=?')->execute([$id]);$p->prepare('DELETE FROM worker_profiles WHERE id=?')->execute([$id]);}
    foreach($ids as $id){$p->prepare('DELETE FROM notifications WHERE user_id=?')->execute([$id]);$p->prepare('DELETE FROM admin_audit_log WHERE admin_id=?')->execute([$id]);$p->prepare('DELETE FROM users WHERE id=?')->execute([$id]);}
    $columns=array_keys($original);$set=implode(',',array_map(fn($c)=>'`'.$c.'`=?',$columns));$p->prepare('UPDATE service_catalog SET '.$set.' WHERE id=?')->execute(array_merge(array_values($original),[$sid]));$p->commit();
}
check2b(rows2b($p)===$before,'Every test database row restored, including historical booking snapshots and audits');
$dev->exec('SET TRANSACTION READ ONLY');$dev->beginTransaction();check2b(rows2b($dev)===$devBefore,'Development data unchanged');$dev->rollBack();
echo "$count Phase 2B checks passed; synthetic rows removed; no files, email, jobs or shared sessions used.\n";
