<?php
// Phase 3 advisory checks. --verify reads only the named synthetic test database.
if (PHP_SAPI !== 'cli' || !in_array($argv[1] ?? '', ['--pure','--seed','--verify'],true)) exit(2);
require_once __DIR__.'/../includes/worker_identity_checks.php';
require_once __DIR__.'/../includes/profile_uploads.php';
function phase3Check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label."\n";
}
if ($argv[1]==='--pure') {
    $ocr=static fn(string $text): array => ['front'=>['status'=>'ok','text'=>$text]];
    phase3Check(workerIdentityCompareName('Alex Sample',$ocr('NAME: ALEX SAMPLE'))['status']==='match','exact labeled name');
    phase3Check(workerIdentityCompareName('Maria De La Cruz',$ocr('NAME: CRUZ, MARIA DELA'))['status']==='match','compound surname and reversed format');
    phase3Check(workerIdentityCompareName('Juan Dela Cruz',$ocr('NAME: DELA CRUZ JUAN'))['status']==='match','reversed name order without comma');
    phase3Check(workerIdentityCompareName('Juan Santos Dela Cruz',$ocr('NAME: JUAN S. DELA CRUZ'))['status']==='match','middle initial matches registered middle name');
    phase3Check(workerIdentityCompareName('Juan S. Dela Cruz',$ocr('NAME: JUAN SANTOS DELA CRUZ'))['status']==='match','registered initial matches full middle name');
    phase3Check(workerIdentityCompareName('John Smith',$ocr('NAME: J0HN SMITH'))['status']==='possible_match','OCR uncertainty');
    phase3Check(workerIdentityCompareName('John A Smith',$ocr('NAME: JOHN B SMITH'))['status']==='possible_match','middle-name variation');
    phase3Check(workerIdentityCompareName('Juan Santos Cruz',$ocr("SURNAME: CRUZ\nGIVEN NAMES: JUAN"))['status']==='possible_match','missing OCR middle field cannot establish full-name match');
    phase3Check(workerIdentityPrecheckAttemptEligible('ok',true),'passing-quality inconclusive document consumes one attempt');
    phase3Check(!workerIdentityPrecheckAttemptEligible('ok',false),'inconclusive photo quality never consumes an attempt');
    phase3Check(!workerIdentityPrecheckAttemptEligible('unreadable',false),'failed photo quality never consumes an attempt');
    foreach (['timeout','engine_error','engine_unavailable','file_unavailable','output_too_large','unsupported_image'] as $technicalStatus) {
        phase3Check(!workerIdentityPrecheckAttemptEligible($technicalStatus,true),$technicalStatus.' cannot consume an inconclusive attempt');
    }
    $attemptKey=workerIdentityPrecheckAttemptKey(7,'front');
    phase3Check($attemptKey!==workerIdentityPrecheckAttemptKey(8,'front'),'another worker cannot inherit manual-review attempts');
    phase3Check($attemptKey===workerIdentityPrecheckAttemptKey(7,'front'),'changing name or ID type cannot reset attempts within the verification session');
    phase3Check(workerIdentityPrecheckSubmissionAllowed([
        'status'=>'passed','can_submit'=>true,'attempt_count'=>1,
        'attempt_logs'=>[['attempt_count'=>1]]
    ]),'a passed precheck permits submission with its counted history');
    phase3Check(workerIdentityPrecheckSubmissionAllowed([
        'status'=>'escalated','can_submit'=>true,'manual_review_available'=>true,'attempt_count'=>3,
        'attempt_logs'=>[['attempt_count'=>1],['attempt_count'=>2],['attempt_count'=>3]]
    ]),'only a complete three-attempt escalation permits manual review submission');
    phase3Check(!workerIdentityPrecheckSubmissionAllowed([
        'status'=>'escalated','can_submit'=>true,'manual_review_available'=>true,'attempt_count'=>2,
        'attempt_logs'=>[['attempt_count'=>1],['attempt_count'=>2]]
    ]),'escalation cannot submit before all three attempts');
    phase3Check(workerIdentityCompareName('Juan Santos Cruz Ramos',$ocr("SURNAME: RAMOS\nGIVEN NAMES: JUAN S"))['status']==='possible_match','missing second middle component cannot establish full-name match');
    phase3Check(workerIdentityCompareName('Pedro Santos Cruz',$ocr("SURNAME: CRUZ\nGIVEN NAMES: JUAN"))['status']==='mismatch','different first name remains blocked');
    phase3Check(workerIdentityCompareName('Jane Doe',$ocr('NAME: ANNA REYES'))['status']==='mismatch','labeled name conflict is advisory');
    phase3Check(workerIdentityCompareName('Jane Doe',$ocr('UNREADABLE 123'))['status']==='unable_to_determine','missing reliable name');

    // Stacked multi-line PhilSys National ID format
    $stacked = $ocr("REPUBLIC OF THE PHILIPPINES\nSURNAME\nDELA CRUZ\nGIVEN NAMES\nJUAN\nMIDDLE NAME\nSANTOS");
    phase3Check(workerIdentityCompareName('Juan Santos Dela Cruz', $stacked)['status']==='match', 'stacked PhilSys format name match');
    phase3Check(workerIdentityOcrNameHint($stacked)==='JUAN SANTOS DELA CRUZ', 'stacked PhilSys name hint assembled');

    // School ID rejection & organization filter tests
    $schoolOcr = $ocr("STi West Negros University\nBanatao J\n‘Awyn C. |\nformation Teebnology\nq\nms");
    phase3Check(workerIdentityDetectSchoolId($schoolOcr)===true, 'school ID detected from academic keywords');
    phase3Check(workerIdentityOcrNameHint($schoolOcr)===null, 'school name never returned as person candidate');
    phase3Check(in_array(workerIdentityCompareName('Alwyn Banatao', $schoolOcr)['reason'], ['unsupported_school_id','no_reliable_name_text'], true), 'school ID comparison reports unsupported document');

    $good=workerIdentityImageQuality('assets/uploads/verifications/phase2synthetic_clear.png','ok');
    $blur=workerIdentityImageQuality('assets/uploads/verifications/phase2synthetic_blurry.png','unreadable');
    $dark=workerIdentityImageQuality('assets/uploads/verifications/phase3synthetic_dark.png','unreadable');
    $blank=workerIdentityImageQuality('assets/uploads/verifications/phase2synthetic_blank.png','unreadable');
    phase3Check($good['status']==='pass','clear image passes configured quality screen');
    phase3Check(in_array('possible_blur',$blur['reasons'],true),'blur warning');
    phase3Check(in_array('too_dark',$dark['reasons'],true),'low-light warning');
    phase3Check(in_array('overexposed',$blank['reasons'],true),'overexposure warning');
    phase3Check(workerIdentityImageQuality('../escape.png','ok')['status']==='invalid','path traversal rejected');

    // Orientation-independent mobile camera dimension check (480x640 portrait)
    if (file_exists(__DIR__ . '/../assets/uploads/verifications/2995b7619ca15888a3d215fb7519d073.jpg')) {
        $portrait = workerIdentityImageQuality('assets/uploads/verifications/2995b7619ca15888a3d215fb7519d073.jpg', 'ok');
        phase3Check($portrait['status']==='pass' && !in_array('small_dimensions', $portrait['reasons'], true), 'portrait 480x640 mobile capture passes quality screen');
    }

    $none=['possible_duplicate'=>false,'signals'=>[],'scan_complete'=>true];
    phase3Check(workerIdentityAutomatedAssessment('Alex Sample',$ocr('NAME: ALEX SAMPLE'),['front'=>$good],$none)['recommendation']==='prechecks_passed','prechecks passed remains advisory');
    phase3Check(workerIdentityAutomatedAssessment('Jane Doe',$ocr('NAME: ANNA REYES'),['front'=>$good],$none)['recommendation']==='needs_manual_review','name mismatch sent to review');
    phase3Check(workerIdentityAutomatedAssessment('Alwyn Banatao', $schoolOcr, ['front'=>$good], $none)['recommendation']==='needs_manual_review', 'school ID forces manual review');
    phase3Check(in_array('unsupported_school_id', workerIdentityAutomatedAssessment('Alwyn Banatao', $schoolOcr, ['front'=>$good], $none)['reasons'], true), 'unsupported_school_id included in advisory reasons');
    phase3Check(workerIdentityAutomatedAssessment('Alex Sample',['front'=>['status'=>'unreadable','text'=>'']],['front'=>$blur],$none)['recommendation']==='resubmission_recommended','unreadable ID suggests resubmission');
    $duplicateSignal=['possible_duplicate'=>true,'signals'=>['same_image_other_worker'],'scan_complete'=>true];
    phase3Check(workerIdentityAutomatedAssessment('Alex Sample',['front'=>['status'=>'unreadable','text'=>'']],['front'=>$blur],$duplicateSignal)['recommendation']==='needs_manual_review','duplicate evidence remains in manual review despite poor quality');
    phase3Check(workerIdentityAutomatedAssessment('Alex Sample',['front'=>['status'=>'unreadable','text'=>'']],['front'=>['status'=>'warning','reasons'=>['ocr_unreadable']]],$none)['recommendation']==='needs_manual_review','OCR-only uncertainty stays in manual review');
    phase3Check(workerIdentityAutomatedAssessment('Alex Sample',$ocr('NAME: ALEX SAMPLE'),['front'=>['status'=>'warning','reasons'=>['too_dark']]],$none)['recommendation']==='needs_manual_review','single quality warning does not force correction');
    phase3Check(workerIdentityAutomatedAssessment('Alex Sample',$ocr('NAME: ALEX SAMPLE'),['front'=>['status'=>'invalid','reasons'=>['invalid_image']]],$none)['recommendation']==='resubmission_recommended','corrupt image requests correction');
    phase3Check(workerIdentityAutomatedAssessment('Alex Sample',['front'=>['status'=>'timeout','text'=>'']],['front'=>$good],$none)['recommendation']==='processing_failed','OCR timeout is processing failure');

    // Calibrated GD blur detection checks
    phase3Check(isset($good['laplacian_variance']) && $good['laplacian_variance'] > 500, 'clear image has high Laplacian variance');
    phase3Check(isset($blur['laplacian_variance']) && $blur['laplacian_variance'] < 10.0, 'blurry image has low Laplacian variance');
    phase3Check(in_array('severe_blur', $blur['reasons'], true), 'unreadable blurry image flagged as severe_blur');

    // Document type classification & mismatch detection
    $schoolNationalId = workerIdentityAutomatedAssessment('Jesmark Dizon', $schoolOcr, ['front'=>$good], $none, 'Philippine National ID');
    phase3Check($schoolNationalId['recommendation'] === 'resubmission_recommended', 'school ID submitted as National ID recommends resubmission');
    phase3Check(in_array('unsupported_school_id', $schoolNationalId['reasons'], true), 'school ID reason included');

    $ltoOcr = $ocr("REPUBLIC OF THE PHILIPPINES\nLAND TRANSPORTATION OFFICE\nDRIVER'S LICENSE\nRESTRICTIONS: 1,2\nDL NO: A01-12-345678");
    phase3Check(workerIdentityClassifyDocument($ocr("LAND TRANSPORTATION OFFICE\nDRIVER'S LICENSE"),"Driver's License")['status']==='match','apostrophe-normalized driver license plus LTO issuer');
    phase3Check(workerIdentityClassifyDocument($ocr('REPUBLIKA NG PILIPINAS'), 'Philippine National ID')['status']==='inconclusive','generic country heading alone does not classify National ID');
    phase3Check(workerIdentityClassifyDocument($ocr('PHILIPPINE PASSPORT'), 'Philippine Passport')['status']==='inconclusive','passport title alone does not classify passport');
    phase3Check(workerIdentityClassifyDocument($ocr('PRC'), 'PRC Professional ID')['status']==='inconclusive','PRC abbreviation alone does not classify professional ID');
    phase3Check(workerIdentityClassifyDocument($ocr("DRIVER'S LICENSE"),"Driver's License")['status']==='inconclusive','driver title alone remains insufficient');
    phase3Check(workerIdentityClassifyDocument($ltoOcr,"Driver's License")['status']==='match','driver license profile confirms from LTO fields');
    $ltoMismatch = workerIdentityAutomatedAssessment('Juan Dela Cruz', $ltoOcr, ['front'=>$good], $none, 'Philippine National ID');
    phase3Check($ltoMismatch['recommendation'] === 'resubmission_recommended', 'Driver License submitted as National ID recommends resubmission');
    phase3Check(in_array('possible_document_type_mismatch', $ltoMismatch['reasons'], true), 'document type mismatch reason included');

    // Inconclusive document text must NOT reject
    $unclearDocTypeOcr = $ocr("JUAN DELA CRUZ\n1234 MAIN ST");
    $unclearDocAssessment = workerIdentityAutomatedAssessment('Juan Dela Cruz', $unclearDocTypeOcr, ['front'=>$good], $none, 'Philippine National ID');
    phase3Check($unclearDocAssessment['recommendation'] === 'needs_manual_review', 'unconfirmed name evidence stays inconclusive');

    // Full name matching variations
    phase3Check(workerIdentityCompareName('Juan Dela Cruz', $ocr('NAME: PEDRO SANTOS'))['status'] === 'mismatch', 'confident different full name is mismatch');
    phase3Check(workerIdentityCompareName('Juan Dela Cruz', $ocr('NAME: JUAN DE LA CRUZ'))['status'] === 'match', 'compound surname spacing matches');
    phase3Check(workerIdentityCompareName('Juan Santos Dela Cruz', $ocr('NAME: JUAN S DELA CRUZ'))['status'] === 'match', 'middle initial without dot matches');
    phase3Check(workerIdentityCompareName('Maria Santos Reyes', $ocr('NAME: REYES, MARIA SANTOS'))['status'] === 'match', 'comma separated Last, First Middle matches');
    phase3Check(workerIdentityCompareName('Alex Sample',$ocr('ALEX SAMPLE'))['status']==='unable_to_determine','unlabeled text cannot claim a match');
    $conflictingNames=$ocr("NAME: JUAN DELA CRUZ\nFULL NAME: PEDRO SANTOS");
    $conflictingComparison=workerIdentityCompareName('Juan Dela Cruz',$conflictingNames);
    phase3Check($conflictingComparison['status']==='possible_match','contradictory labeled names stay inconclusive');
    phase3Check(workerIdentityOcrNameHint($conflictingNames,$conflictingComparison)===$conflictingComparison['candidate'],'displayed hint is the compared candidate');

    // Bilingual National ID labels in same lines, split label rows, and adjacent columns.
    $bilingual=$ocr("APELYIDO / LAST NAME: DELA CRUZ\nMGA PANGALAN / GIVEN NAMES: JUAN\nGITNANG APELYIDO / MIDDLE NAME: SANTOS");
    phase3Check(workerIdentityCompareName('Juan Santos Dela Cruz',$bilingual,'Philippine National ID')['status']==='match','same-line Filipino/English labels map values');
    phase3Check(workerIdentityOcrNameHint($bilingual)==='JUAN SANTOS DELA CRUZ','bilingual assembled name candidate is displayed');
    $splitBilingual=$ocr("APELYIDO\nLAST NAME\nDELA CRUZ\nMGA PANGALAN\nGIVEN NAMES\nJUAN\nGITNANG APELYIDO\nMIDDLE NAME\nSANTOS");
    phase3Check(workerIdentityCompareName('Juan Santos Dela Cruz',$splitBilingual,'Philippine National ID')['status']==='match','split bilingual label rows map adjacent values');
    $stackedBilingual=$ocr("APELYIDO / LAST NAME\nDELA CRUZ\nMGA PANGALAN / GIVEN NAMES\nJUAN\nGITNANG APELYIDO / MIDDLE NAME\nSANTOS");
    phase3Check(workerIdentityCompareName('Juan Santos Dela Cruz',$stackedBilingual,'Philippine National ID')['status']==='match','stacked bilingual labels map their following values');
    $fusedColumnLabels=$ocr("APELYIDO / LAST NAME: DELA CRUZ\nMGA PANGALAN / GIVEN NAMESUAN\nGITNANG APELYIDO / MIDDLE NSANEFOS");
    phase3Check(workerIdentityCompareName('Juan Santos Dela Cruz',$fusedColumnLabels,'Philippine National ID')['status']==='unable_to_determine','fused OCR labels and values never become a mismatch');

    // 1. Passport MRZ parsing & name matching
    $passportOcr = $ocr("REPUBLIC OF THE PHILIPPINES\nPASSPORT\nP<PHLCRUZ<<JUAN<SANTOS<<<<<<<<<<<<<<<<<<<<<\nEC12345678PHL8501015M3001015<<<<<<<<<<<<<<02");
    phase3Check(workerIdentityClassifyDocument($passportOcr,'Philippine Passport')['status']==='match','passport data page and MRZ indicators classify');
    $passportComp = workerIdentityCompareName('Juan Santos Cruz', $passportOcr);
    phase3Check($passportComp['status'] === 'match', 'passport MRZ extracted name matches registered name');
    phase3Check($passportComp['candidate'] === 'JUAN SANTOS CRUZ', 'passport MRZ candidate formatted as First Middle Last');
    phase3Check(workerIdentityOcrNameHint($passportOcr, $passportComp) === 'JUAN SANTOS CRUZ', 'hint matches compared candidate exactly');

    // 2. Symmetric cross-type mismatch detection
    $passportSelectedMismatch = workerIdentityClassifyDocument($ltoOcr, 'Philippine Passport');
    phase3Check($passportSelectedMismatch['status'] === 'mismatch' && $passportSelectedMismatch['detected'] === "Driver's License", 'LTO detected as Driver License mismatch against Passport');

    $umidOcr = $ocr("REPUBLIC OF THE PHILIPPINES\nUNIFIED MULTI-PURPOSE ID\nCRN-0111-2345678-9\nJUAN DELA CRUZ");
    phase3Check(workerIdentityClassifyDocument($umidOcr,'UMID')['status']==='match','UMID unified multi-purpose markers classify');
    $driverSelectedMismatch = workerIdentityClassifyDocument($umidOcr, "Driver's License");
    phase3Check($driverSelectedMismatch['status'] === 'mismatch' && $driverSelectedMismatch['detected'] === 'UMID', 'UMID detected as mismatch against Driver License');

    $prcOcr = $ocr("PROFESSIONAL REGULATION COMMISSION\nPROFESSIONAL IDENTIFICATION CARD\nREGISTERED MASTER PLUMBER\nJUAN DELA CRUZ");
    phase3Check(workerIdentityClassifyDocument($prcOcr,'PRC Professional ID')['status']==='match','PRC professional identification markers classify');
    $umidSelectedMismatch = workerIdentityClassifyDocument($prcOcr, 'UMID');
    phase3Check($umidSelectedMismatch['status'] === 'mismatch' && $umidSelectedMismatch['detected'] === 'PRC Professional ID', 'PRC detected as mismatch against UMID');

    $ePhilIdOcr = $ocr("PAMBANSANG PAGKAKAKILANLAN\nPHILIPPINE IDENTIFICATION SYSTEM\nePhilID\nJUAN DELA CRUZ");
    $nationalMatch = workerIdentityClassifyDocument($ePhilIdOcr, 'Philippine National ID');
    phase3Check($nationalMatch['status'] === 'match', 'ePhilID matches Philippine National ID selected category');

    $digitalIdOcr = $ocr("DIGITAL NATIONAL ID\nREPUBLIC OF THE PHILIPPINES\nPHILIPPINE IDENTIFICATION SYSTEM\nJUAN DELA CRUZ");
    $digitalMatch = workerIdentityClassifyDocument($digitalIdOcr, 'Philippine National ID');
    phase3Check($digitalMatch['status'] === 'match', 'Digital National ID matches Philippine National ID selected category');
    phase3Check(workerIdentityClassifyDocument($ocr("DIGITAL NATIONAL ID\nNATIONAL-ID.GOV.PH"),'Philippine National ID')['status']==='match','digital National ID URL punctuation normalizes');
    phase3Check(workerIdentityClassifyDocument($ocr("ePhilID\nPAMBANSANG PAGKAKAKILANLAN"),'Philippine National ID')['status']==='match','printed ePhilID bilingual markers normalize');
    phase3Check(workerIdentityClassifyDocument($ocr("LAND TRANSPORTATION OFFICE\nDRIVER'S LICENSE\nPHILSYS"),"Driver's License")['status']==='inconclusive','contradictory ID indicators remain inconclusive');
    phase3Check(workerIdentityDocumentProfile("PHILSYS ePhilID",'Philippine National ID')==='national_id.printed_ephilid','printed ePhilID profile');
    phase3Check(workerIdentityDocumentProfile("Digital National ID national-id.gov.ph",'Philippine National ID')==='national_id.digital','Digital National ID profile');
    phase3Check(workerIdentityDocumentProfile("PhilID PAMBANSANG PAGKAKAKILANLAN",'Philippine National ID')==='national_id.physical','physical PhilID profile');
    phase3Check(workerIdentityDocumentProfile("PASSPORT P<PHL",'Philippine Passport')==='passport.td3','passport data page and TD3 profile');
    phase3Check(workerIdentityDocumentProfile("LTO DRIVER LICENSE", "Driver's License")==='drivers_license.lto','LTO card profile');
    phase3Check(workerIdentityDocumentProfile("PRC PROFESSIONAL IDENTIFICATION CARD",'PRC Professional ID')==='prc.professional_id','PRC professional ID profile');
    phase3Check(workerIdentityDocumentProfile("UMID CRN",'UMID')==='umid.unified_multi_purpose','UMID profile');

    $lowConfidence=$ocr('NAME: ALEX SAMPLE');
    $lowConfidence['front']['words']=array_map(static fn($word)=>['line'=>'1:1:1:1','text'=>$word,'confidence'=>12,'left'=>0],['NAME:','ALEX','SAMPLE']);
    phase3Check(workerIdentityCompareName('Alex Sample',$lowConfidence)['status']==='unable_to_determine','low-confidence labeled name stays inconclusive');
    $tsv="level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n5\t1\t1\t1\t1\t2\t150\t10\t60\t25\t92.0\tLAST\n5\t1\t1\t1\t1\t1\t20\t10\t80\t25\t94.0\tSURNAME:\n5\t1\t1\t1\t1\t3\t220\t10\t90\t25\t90.0\tREYES";
    $parsedTsv=workerIdentityParseTsv($tsv);
    phase3Check($parsedTsv['text']==='SURNAME: LAST REYES','TSV line words ordered by x coordinate');
    phase3Check(count($parsedTsv['words'])===3 && $parsedTsv['words'][1]['confidence']===94.0,'TSV confidence and boxes retained');

    $spatialFixture = static function(array $rows): array {
        $words=[]; $text=[];
        foreach ($rows as $index=>$row) {
            [$value,$x,$y,$confidence]=$row;
            $text[]=$value;
            foreach (explode(' ',$value) as $piece) {
                $words[]=['text'=>$piece,'confidence'=>$confidence,'left'=>$x,'top'=>$y,
                    'width'=>max(8,strlen($piece)*8),'height'=>18,'line'=>'1:1:1:'.($index+1)];
                $x+=max(8,strlen($piece)*8)+5;
            }
        }
        return ['front'=>['status'=>'ok','text'=>implode("\n",$text),'words'=>$words]];
    };
    $spatialNational=$spatialFixture([
        ['DIGITAL NATIONAL ID',20,15,92], ['PHILSYS',20,42,91],
        ['APELYIDO / LAST NAME',20,100,88], ['MGA PANGALAN / GIVEN NAMES',260,100,87],
        ['GITNANG APELYIDO / MIDDLE NAME',520,100,86],
        ['DELA CRUZ',20,130,91], ['JUAN',260,130,90], ['SANTOS',520,130,89],
        ['BAC0LOD CITY',20,170,95]
    ]);
    $spatialMatch=workerIdentityCompareName('Juan Santos Dela Cruz',$spatialNational,'Philippine National ID');
    phase3Check($spatialMatch['status']==='match' && $spatialMatch['source']==='tsv_spatial_components',
        'bilingual Digital ID columns bind holder fields by TSV coordinates');
    phase3Check($spatialMatch['candidate']==='JUAN SANTOS DELA CRUZ' && workerIdentityOcrNameHint($spatialNational,$spatialMatch)===$spatialMatch['candidate'],
        'displayed spatial candidate is exactly the compared candidate');
    phase3Check(workerIdentityCompareName('Pedro Santos Dela Cruz',$spatialNational,'Philippine National ID')['status']==='mismatch',
        'different registered first name cannot match spatial holder fields');
    $partialNational=$spatialFixture([
        ['DIGITAL NATIONAL ID',20,15,92], ['PHILSYS',20,42,91],
        ['APELYIDO',20,100,88], ['MGA PANGALAN',260,100,87],
        ['DELA CRUZ',20,130,91], ['JUAN',260,130,90]
    ]);
    phase3Check(workerIdentityCompareName('Juan Santos Dela Cruz',$partialNational,'Philippine National ID')['status']==='possible_match',
        'missing OCR middle name stays inconclusive with registered middle name');
    $weakNational=$spatialNational;
    foreach ($weakNational['front']['words'] as &$word) {
        if ($word['top']===100 && $word['left']<260) $word['confidence']=37;
    }
    unset($word);
    phase3Check(workerIdentityCompareName('Juan Santos Dela Cruz',$weakNational,'Philippine National ID')['status']==='unable_to_determine',
        'low confidence surname label cannot establish a spatial name');
    $spatialDriver=$spatialFixture([
        ['LAND TRANSPORTATION OFFICE',20,10,90], ["DRIVER'S LICENSE",20,40,90],
        ['SURNAME: CRUZ',20,100,91], ['GIVEN NAMES: JUAN',20,130,90], ['MIDDLE NAME: SANTOS',20,160,89]
    ]);
    phase3Check(workerIdentityCompareName('Juan Santos Cruz',$spatialDriver,"Driver's License")['status']==='match',
        'Driver License labeled TSV fields compare independently of registration');
    phase3Check(workerIdentityCompareName('Juan Santos Cruz',$spatialDriver,'Philippine National ID')['status']==='unable_to_determine',
        'wrong selected document cannot lend its profile to spatial name extraction');
    $contradictorySpatial=$spatialDriver;
    $contradictorySpatial['front']['words'][]=['text'=>'REYES','confidence'=>90,'left'=>20,'top'=>210,
        'width'=>48,'height'=>18,'line'=>'1:1:1:20'];
    $contradictorySpatial['front']['words'][]=['text'=>'SURNAME:','confidence'=>90,'left'=>20,'top'=>180,
        'width'=>75,'height'=>18,'line'=>'1:1:1:19'];
    phase3Check(workerIdentityCompareName('Juan Santos Cruz',$contradictorySpatial,"Driver's License")['status']==='unable_to_determine',
        'contradictory spatial surname fields cannot establish a match');

    // 3. Name candidate binding consistency
    $multiCandidateOcr = $ocr("REPUBLIC OF THE PHILIPPINES\nDRIVER'S LICENSE\nNAME: DELA CRUZ, JUAN SANTOS\nADDRESS: BACOLOD CITY\nORGANIZATION: FixItPro");
    $comp = workerIdentityCompareName('Juan Santos Dela Cruz', $multiCandidateOcr);
    phase3Check($comp['status'] === 'match', 'multi-candidate license name matches');
    phase3Check(isset($comp['candidate']) && $comp['candidate'] !== '', 'candidate is populated');
    phase3Check(workerIdentityOcrNameHint($multiCandidateOcr, $comp) === $comp['candidate'], 'workerIdentityOcrNameHint matches comparison candidate exactly');
    exit;
}
require_once __DIR__.'/../includes/config.php';
$pdo=new PDO('mysql:host=127.0.0.1;port=3307;dbname=fixitpro_identity_phase1_test;charset=utf8mb4',DB_USER,DB_PASS,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$identity=$pdo->query('SELECT DATABASE() db,@@port port,@@datadir dir')->fetch(PDO::FETCH_ASSOC);
if ($identity['db']!=='fixitpro_identity_phase1_test' || (int)$identity['port']!==3307
    || strcasecmp(rtrim(str_replace('/','\\',$identity['dir']),'\\'),'C:\\xampp\\mysql\\data')!==0)
    throw new RuntimeException('Phase 3 test database identity check failed.');
if ($argv[1]==='--seed') {
    $tag=bin2hex(random_bytes(5));
    if (!function_exists('imagecreatefrompng')) throw new RuntimeException('GD is required for synthetic image seeding.');
    $uniqueFront='phase3synthetic_resubmit_'.$tag.'.png';
    $source=imagecreatefrompng(__DIR__.'/../assets/uploads/verifications/phase3synthetic_dark.png');
    foreach (str_split($tag) as $index=>$digit) {
        $color=imagecolorallocate($source,hexdec($digit)*14,20,20);
        imagesetpixel($source,5+$index,5,$color);
    }
    if (!imagepng($source,__DIR__.'/../assets/uploads/verifications/'.$uniqueFront))
        throw new RuntimeException('Synthetic test image could not be stored.');
    imagedestroy($source);
    foreach (['resubmit','cross_worker'] as $case) {
        $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,0,NOW())")
            ->execute(['Synthetic Phase3 '.$case,'identity-phase3-'.$case.'-'.$tag.'@example.test',password_hash(bin2hex(random_bytes(16)),PASSWORD_DEFAULT)]);
        $userId=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$userId]);
        $workerId=(int)$pdo->lastInsertId();
        if ($case==='resubmit') {
            $oldGroup=bin2hex(random_bytes(16));
            foreach (['front'=>$uniqueFront,'selfie'=>'phase2synthetic_blank.png'] as $kind=>$filename) {
                $pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,submission_group,evidence_kind,capture_method,status) VALUES (?,'Philippine Passport',?,?,?,'manual_upload','rejected')")
                    ->execute([$workerId,'assets/uploads/verifications/'.$filename,$oldGroup,$kind]);
            }
        }
        $group=bin2hex(random_bytes(16));
        $front=$case==='resubmit'?$uniqueFront:'phase2synthetic_clear.png';
        foreach (['front'=>$front,'selfie'=>'phase2synthetic_blank.png'] as $kind=>$filename) {
            $pdo->prepare("INSERT INTO worker_verifications(worker_id,document_type,file_path,submission_group,evidence_kind,capture_method,status) VALUES (?,'Philippine Passport',?,?,?,'manual_upload','pending')")
                ->execute([$workerId,'assets/uploads/verifications/'.$filename,$group,$kind]);
        }
    }
    echo "Two synthetic duplicate-screening groups seeded.\n";
    exit;
}
$rows=$pdo->query("SELECT u.id,u.is_verified,p.id precheck_id,p.status,p.name_comparison,p.possible_duplicate,p.authenticity_status,p.ocr_results
    FROM worker_identity_prechecks p JOIN worker_profiles wp ON wp.id=p.worker_id JOIN users u ON u.id=wp.user_id
    WHERE u.email LIKE 'identity-ocr-%@example.test' AND p.ocr_results IS NOT NULL ORDER BY u.id DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
phase3Check(count($rows)===3,'three synthetic submissions available');
foreach ($rows as $row) {
    $ocr=json_decode($row['ocr_results'],true,512,JSON_THROW_ON_ERROR);
    $checks=$ocr['automated_checks'] ?? null;
    phase3Check(is_array($checks) && ($checks['version'] ?? null)===1,'structured advisory checks persisted');
    phase3Check(in_array($checks['recommendation'],['prechecks_passed','needs_manual_review','resubmission_recommended','processing_failed'],true),'recommendation in approved set');
    phase3Check((int)$row['is_verified']===0 && $row['authenticity_status']==='not_checked','no verification or authenticity claim');
    phase3Check(!isset($checks['duplicate']['other_worker_id'],$checks['duplicate']['hashes']),'no other worker identity or file hashes persisted');
    $q=$pdo->prepare('SELECT COUNT(*) FROM worker_identity_precheck_events WHERE precheck_id=?');
    $q->execute([$row['precheck_id']]);
    phase3Check((int)$q->fetchColumn()===3,'single Phase 3 audit event after repeated processing');
}
$q=$pdo->query("SELECT u.name,u.is_verified,p.worker_id,p.submission_group,p.ocr_results FROM worker_identity_prechecks p
    JOIN worker_profiles wp ON wp.id=p.worker_id JOIN users u ON u.id=wp.user_id
    WHERE u.email LIKE 'identity-phase3-%@example.test' ORDER BY u.id DESC LIMIT 2");
$duplicateRows=$q->fetchAll(PDO::FETCH_ASSOC);
phase3Check(count($duplicateRows)===2,'duplicate-screening submissions persisted');
foreach ($duplicateRows as $row) {
    $duplicate=json_decode($row['ocr_results'],true,512,JSON_THROW_ON_ERROR)['automated_checks']['duplicate'];
    $front=$pdo->prepare("SELECT file_path FROM worker_verifications WHERE worker_id=? AND submission_group=? AND evidence_kind='front'");
    $front->execute([$row['worker_id'],$row['submission_group']]);
    $current=workerIdentityDuplicateSignals($pdo,(int)$row['worker_id'],$row['submission_group'],['front'=>$front->fetchColumn()]);
    phase3Check($current['possible_duplicate']===$duplicate['possible_duplicate'],'recomputed duplicate result is stable');
    if (str_contains($row['name'],'resubmit')) phase3Check(!$duplicate['possible_duplicate']
        && in_array('same_worker_resubmission',$duplicate['signals'],true),'same-worker resubmission remains non-suspicious');
    else phase3Check($duplicate['possible_duplicate']
        && in_array('same_image_other_worker',$duplicate['signals'],true),'cross-worker exact image flagged for review');
    phase3Check((int)$row['is_verified']===0,'duplicate check never verifies worker');
}
