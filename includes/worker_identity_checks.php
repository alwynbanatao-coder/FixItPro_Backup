<?php
/** Advisory checks on an existing, completed OCR precheck. Never decides identity approval. */
require_once __DIR__ . '/worker_identity_ocr.php';

function workerIdentityNameTokens(string $value): array
{
    $value = mb_strtoupper(trim($value), 'UTF-8');
    // Normalize compound surname prefixes so they form a single unified token
    $value = preg_replace('/\b(?:DE\s+LA|DELA)\s+/u', 'DELA', $value);
    $value = preg_replace('/\b(?:DE\s+LOS|DELOS)\s+/u', 'DELOS', $value);
    $value = preg_replace('/\b(?:SANTA|STA)\.?\s+/u', 'STA', $value);
    $value = preg_replace('/\b(?:SANTO|STO)\.?\s+/u', 'STO', $value);
    $value = preg_replace('/\b(?:SAN)\s+/u', 'SAN', $value);
    $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value);
    return array_values(array_filter(
        explode(' ', trim((string)$value)),
        static fn(string $token): bool => $token !== '' && !in_array($token, ['JR','SR','II','III','IV','V'], true)
    ));
}

/** Non-person entity, header, label, address, or organization detector. */
function workerIdentityIsNonPersonLine(string $line): bool
{
    $line = trim($line);
    if ($line === '') return true;
    if (preg_match('/\d{3,}/u', $line)) return true; // Numbers like ID numbers or dates are not names

    $clean = ' ' . mb_strtoupper(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $line), 'UTF-8') . ' ';

    // Academic & school terms and names
    if (preg_match('/\b(?:UNIVERSITY|UNIBERSIDAD|COLLEGE|CAMPUS|ACADEMY|INSTITUTE|INSTITUTION|SCHOOL|ESKUWELA|SEMINARY|POLYTECHNIC|STUDENT|ENROLLMENT|SEMESTER|FACULTY|DEPED|CHED|BACHELOR|DIPLOMA|ALUMNUS|ALUMNI|COURSE|CURRICULUM|WEST\s+NEGROS|DE\s+LA\s+SALLE|ATENEO|SAN\s+AGUSTIN|SANTO\s+TOMAS|FAR\s+EASTERN|MAPUA|AMA|STI)\b/u', $clean)) {
        return true;
    }
    // Government agencies, departments, commissions
    if (preg_match('/\b(?:REPUBLIC|REPUBLIKA|PHILIPPINES|PILIPINAS|GOVERNMENT|PAMAHALAAN|DEPARTMENT|KAGAWARAN|COMMISSION|KOMISYON|BUREAU|KAWANIHAN|AUTHORITY|AGENCY|BOARD|COUNCIL|OFFICE|TANGGAPAN)\b/u', $clean)) {
        return true;
    }
    if (preg_match('/\b(?:LAND\s+TRANSPORTATION|LTO|POSTAL|PHLPOST|COMELEC|SOCIAL\s+SECURITY|SSS|GSIS|PHILHEALTH|PAG\s*IBIG|HDMF|INTERNAL\s+REVENUE|BIR|PRC|PSA|NSO|OWWA|POEA|MARINA|DFA|DOTR|DOLE|PNP|NBI|AFP)\b/u', $clean)) {
        return true;
    }
    // Document headers & card types
    if (preg_match('/\b(?:NATIONAL\s+ID|PHILID|IDENTIFICATION|IDENTITY\s+CARD|DRIVER\s+LICENSE|DRIVERS\s+LICENSE|VOTER|PASSPORT|PASAPORTE|SYNTHETIC|DOCUMENT|POSTAL\s+ID|UMID|SENIOR\s+CITIZEN|PWD|TIN\s+CARD)\b/u', $clean)) {
        return true;
    }
    // Card fields, labels & attributes
    if (preg_match('/\b(?:SURNAME\w*|LAST\s+NAME\w*|APELYIDO\w*|GIVEN\s+NAME\w*|FIRST\s+NAME\w*|MGA\s+PANGALAN\w*|MIDDLE\s+NAME\w*|GITNANG\s+APELYIDO\w*|MAIDEN\s+NAME\w*|SUFFIX|FULL\s+NAME\w*|SEX|GENDER|KASARIAN|DATE\s+OF\s+BIRTH|DOB|BIRTHDATE|KAPANGANAKAN|PLACE\s+OF\s+BIRTH|CITIZENSHIP|NATIONALITY|PAGKAMAMAYAN|BLOOD\s+TYPE|HEIGHT|WEIGHT|CIVIL\s+STATUS|MARITAL\s+STATUS|TIRAHAN|ZIP\s+CODE|DATE\s+OF\s+ISSUE|DATE\s+OF\s+EXPIRATION|EXPIRY\s+DATE|EXPIRATION|VALID\s+UNTIL|RESTRICTIONS|CONDITIONS|AGENCY\s+CODE|LICENSE\s+NO|CRN|CARD\s+NO|SERIAL\s+NO|SIGNATURE|LAGDA|BEARER|HOLDER|OFFICIAL\s+RECEIPT)\b/u', $clean)) {
        return true;
    }
    // Location keywords (Address components)
    if (preg_match('/\b(?:BARANGAY|BRGY|MUNICIPALITY|CITY|PROVINCE|LUNGSOD|LALAWIGAN|PUROK|ZONE|BLOCK|LOT|STREET|ST|AVENUE|AVE|ROAD|RD|BLVD|BOULEVARD|HIGHWAY|SUBDIVISION|SUBD|POBLACION)\b/u', $clean)) {
        return true;
    }
    // Business, Corporate, & Organization keywords
    if (preg_match('/\b(?:INC|INCORPORATED|CORP|CORPORATION|LTD|LIMITED|COMPANY|FOUNDATION|HOSPITAL|CHURCH|ASSOCIATION|ORGANIZATION|FEDERATION|BANK|BANKING|ENTERPRISES|SERVICES|HOLDINGS|GROUP|TECHNOLOGY|TE[EC]HNOLOG\w*)\b/u', $clean)) {
        return true;
    }
    return false;
}

/** Detects if the submitted document is an unaccepted school/student ID. */
function workerIdentityDetectSchoolId(array $ocrImages): bool
{
    $text = '';
    foreach ($ocrImages as $image) {
        if (is_array($image) && isset($image['text'])) {
            $text .= ' ' . (string)$image['text'];
        }
    }
    $clean = ' ' . mb_strtoupper(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text), 'UTF-8') . ' ';

    $hasSchool = (bool)preg_match('/\b(?:UNIVERSITY|UNIBERSIDAD|COLLEGE|CAMPUS|ACADEMY|INSTITUTE|INSTITUTION|STUDENT|ENROLLMENT|SEMESTER|FACULTY|DEPED|CHED|HIGH\s+SCHOOL|ELEMENTARY\s+SCHOOL|STI|AMA|WEST\s+NEGROS)\b/u', $clean);
    if (!$hasSchool) return false;

    // Check if official government card indicators are present
    $hasGovHeader = (bool)preg_match('/\b(?:REPUBLIC\s+OF\s+THE\s+PHILIPPINES|REPUBLIKA\s+NG\s+PILIPINAS|LAND\s+TRANSPORTATION|LTO|PHILHEALTH|SOCIAL\s+SECURITY|COMMISSION\s+ON\s+ELECTIONS|PHILID|PHILSYS|NATIONAL\s+ID|PASAPORTE|PASSPORT|POSTAL\s+ID|BUREAU\s+OF\s+INTERNAL\s+REVENUE|PROFESSIONAL\s+REGULATION|MARINA)\b/u', $clean);

    return $hasSchool && !$hasGovHeader;
}

/** Layout family used to select field expectations within each accepted ID type. */
function workerIdentityDocumentProfile(string $text, string $selectedType = ''): string
{
    $clean = ' ' . mb_strtoupper(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text), 'UTF-8') . ' ';
    if ($selectedType === 'Philippine National ID') {
        if (preg_match('/\b(?:DIGITAL\s+NATIONAL\s+ID|NATIONAL\s+ID\s+GOV\s+PH|EGOVPH)\b/u', $clean)) return 'national_id.digital';
        if (preg_match('/\b(?:EPHILID|E\s+PHILID|ELECTRONIC\s+PHILID)\b/u', $clean)) return 'national_id.printed_ephilid';
        if (preg_match('/\b(?:PHILID|PHILSYS|PAMBANSANG\s+PAGKAKAKILANLAN|PHILIPPINE\s+IDENTIFICATION\s+CARD)\b/u', $clean)) return 'national_id.physical';
    }
    return match ($selectedType) {
        'Philippine Passport' => 'passport.td3',
        "Driver's License" => 'drivers_license.lto',
        'PRC Professional ID' => 'prc.professional_id',
        'UMID' => 'umid.unified_multi_purpose',
        default => 'unknown',
    };
}

/**
 * Classifies document type using multiple reliable indicators.
 * Requires positive conflicting indicators before returning a mismatch.
 * Uncertain or partial OCR text returns 'inconclusive' for manual review.
 */
function workerIdentityClassifyDocument(array $ocrImages, string $selectedType = ''): array
{
    $text = '';
    foreach ($ocrImages as $image) {
        if (is_array($image) && isset($image['text'])) {
            $text .= ' ' . (string)$image['text'];
        }
    }
    $clean = ' ' . mb_strtoupper(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text), 'UTF-8') . ' ';
    $profile = 'unknown'; // A form selection is not evidence of the actual layout.

    // 1. Check for unaccepted School / Student ID (multiple reliable indicators)
    $hasSchoolKeyword = (bool)preg_match('/\b(?:UNIVERSITY|UNIBERSIDAD|COLLEGE|CAMPUS|ACADEMY|INSTITUTE|INSTITUTION|STUDENT|ENROLLMENT|SEMESTER|FACULTY|DEPED|CHED|HIGH\s+SCHOOL|ELEMENTARY\s+SCHOOL|STI|AMA|WEST\s+NEGROS)\b/u', $clean);
    $hasAcademicRole = (bool)preg_match('/\b(?:STUDENT|ALUMNUS|ALUMNI|COURSE|BACHELOR|BS\s+IN|MAJOR\s+IN|CURRICULUM|SEMESTER|COLLEGIATE)\b/u', $clean);
    $hasGovHeader = (bool)preg_match('/\b(?:REPUBLIC\s+OF\s+THE\s+PHILIPPINES|REPUBLIKA\s+NG\s+PILIPINAS|LAND\s+TRANSPORTATION|LTO|PHILHEALTH|SOCIAL\s+SECURITY|COMMISSION\s+ON\s+ELECTIONS|PHILID|PHILSYS|NATIONAL\s+ID|PASAPORTE|PASSPORT|POSTAL\s+ID|BUREAU\s+OF\s+INTERNAL\s+REVENUE|PROFESSIONAL\s+REGULATION|MARINA)\b/u', $clean);

    if (($hasSchoolKeyword || $hasAcademicRole) && !$hasGovHeader) {
        return [
            'status' => $selectedType !== '' ? 'mismatch' : 'inconclusive',
            'detected' => 'school_id',
            'reason' => 'unsupported_school_id', 'profile'=>$profile
        ];
    }

    if ($selectedType === '' || mb_strlen(trim($clean)) < 15) {
        return ['status' => 'inconclusive', 'detected' => 'unknown', 'reason' => 'document_type_unconfirmed', 'profile'=>$profile];
    }

    // 2. Count distinct indicators for recognized government ID types
    $ltoIndicators = 0;
    if (preg_match('/\b(?:LAND\s+TRANSPORTATION\s+OFFICE|LTO|DEPARTMENT\s+OF\s+TRANSPORTATION|DOTR)\b/u', $clean)) $ltoIndicators++;
    if (preg_match('/\b(?:DRIVER\s*S?\s+LICENSE|DRIVERS\s+LICENSE|NON\s+PROFESSIONAL|PROFESSIONAL\s+DRIVER)\b/u', $clean)) $ltoIndicators++;
    if (preg_match('/\b(?:RESTRICTIONS|CONDITIONS|DL\s+NO|DL\s+CODES?|LICENSE\s+NO|BLOOD\s+TYPE|AGENCY\s+CODE)\b/u', $clean)) $ltoIndicators++;
    if (preg_match('/\b(?:LICENSE\s+NO|DL\s+NO|FO[0-9]-[0-9]{2}-[0-9]{6})\b/u', $clean)
        && preg_match('/\b(?:CONDITIONS|RESTRICTIONS|DL\s+CODES?|AGENCY\s+CODE)\b/u', $clean)) $ltoIndicators++;

    $nationalIdIndicators = 0;
    if (preg_match('/\b(?:PHILID|PHILSYS|PCN|EPHILID|E\s+PHILID|DIGITAL\s+NATIONAL\s+ID|NATIONAL\s+ID\s+GOV\s+PH|EGOVPH)\b/u', $clean)) {
        $nationalIdIndicators += 2;
    } else {
        if (preg_match('/\b(?:PAMBANSANG\s+PAGKAKAKILANLAN|PAMANTAYAN\s+SA\s+PAGKAKAKILANLAN)\b/u', $clean)) $nationalIdIndicators++;
        if (preg_match('/\b(?:PHILIPPINE\s+IDENTIFICATION\s+CARD|PHILIPPINE\s+IDENTIFICATION\s+SYSTEM|PHILIPPINE\s+IDENTIFICATION)\b/u', $clean)) $nationalIdIndicators++;
        if (preg_match('/\b[0-9]{4}-[0-9]{4}-[0-9]{4}-[0-9]{4}\b/u', $clean)) $nationalIdIndicators++;
        if (preg_match('/\b(?:REPUBLIKA\s+NG\s+PILIPINAS|REPUBLIC\s+OF\s+THE\s+PHILIPPINES)\b/u', $clean) && $nationalIdIndicators >= 1) $nationalIdIndicators++;
    }

    $passportIndicators = 0;
    if (preg_match('/\b(?:PASAPORTE|PASSPORT)\b/u', $clean)) $passportIndicators++;
    $hasPassportMrz = (bool)preg_match('/^P<PHL[A-Z<]{10,}/mi', $text);
    if ($hasPassportMrz || preg_match('/\b(?:DEPARTMENT\s+OF\s+FOREIGN\s+AFFAIRS|DFA|TYPE\s+P)\b/u', $clean)) {
        $passportIndicators += $hasPassportMrz ? 2 : 1;
    }

    $umidIndicators = 0;
    if (preg_match('/\b(?:UNIFIED\s+MULTI\s*PURPOSE|UMID)\b/u', $clean)) {
        $umidIndicators += 2;
    } elseif (preg_match('/\b(?:SOCIAL\s+SECURITY\s+SYSTEM|SSS|GSIS)\b/u', $clean) && preg_match('/\bCRN\b/u', $clean)) {
        $umidIndicators += 2;
    } elseif (preg_match('/\b(?:SOCIAL\s+SECURITY|GSIS)\b/u', $clean)) {
        $umidIndicators++;
    }

    $prcIndicators = 0;
    if (preg_match('/\b(?:PROFESSIONAL\s+REGULATION\s+COMMISSION|PRC)\b/u', $clean)) $prcIndicators++;
    if (preg_match('/\b(?:PROFESSIONAL\s+IDENTIFICATION\s+CARD|REGISTRATION\s+NO|BOARD\s+OF)\b/u', $clean)) $prcIndicators++;

    // Symmetric cross-type mismatch detection: >=2 positive conflicting indicators and 0 matching indicators
    $indicators = [
        'Philippine National ID' => $nationalIdIndicators,
        "Driver's License"       => $ltoIndicators,
        'Philippine Passport'    => $passportIndicators,
        'UMID'                   => $umidIndicators,
        'PRC Professional ID'    => $prcIndicators,
    ];

    $selectedCount = $indicators[$selectedType] ?? 0;
    $conflicting = array_keys(array_filter($indicators, static fn(int $count, string $type): bool => $type !== $selectedType && $count >= 2, ARRAY_FILTER_USE_BOTH));
    if (count($conflicting) > 1 || ($conflicting && $selectedCount > 0)) {
        return ['status'=>'inconclusive','detected'=>'unknown','reason'=>'contradictory_document_indicators','profile'=>'unknown'];
    }
    foreach ($indicators as $type => $count) {
        if ($type !== $selectedType && $count >= 2 && $selectedCount === 0) {
            return ['status' => 'mismatch', 'detected' => $type, 'reason' => 'possible_document_type_mismatch', 'profile'=>workerIdentityDocumentProfile($text,$type)];
        }
    }

    if ($selectedType === 'Philippine National ID' && $nationalIdIndicators >= 2) {
        return ['status' => 'match', 'detected' => 'Philippine National ID', 'reason' => 'document_type_verified', 'profile'=>workerIdentityDocumentProfile($text,$selectedType)];
    }
    if ($selectedType === "Driver's License" && $ltoIndicators >= 2) {
        return ['status' => 'match', 'detected' => "Driver's License", 'reason' => 'document_type_verified', 'profile'=>workerIdentityDocumentProfile($text,$selectedType)];
    }
    if ($selectedType === 'Philippine Passport' && $passportIndicators >= 2) {
        return ['status' => 'match', 'detected' => 'Philippine Passport', 'reason' => 'document_type_verified', 'profile'=>workerIdentityDocumentProfile($text,$selectedType)];
    }
    if ($selectedType === 'UMID' && $umidIndicators >= 2) {
        return ['status' => 'match', 'detected' => 'UMID', 'reason' => 'document_type_verified', 'profile'=>workerIdentityDocumentProfile($text,$selectedType)];
    }
    if ($selectedType === 'PRC Professional ID' && $prcIndicators >= 2) {
        return ['status' => 'match', 'detected' => 'PRC Professional ID', 'reason' => 'document_type_verified', 'profile'=>workerIdentityDocumentProfile($text,$selectedType)];
    }

    return ['status' => 'inconclusive', 'detected' => 'unknown', 'reason' => 'document_type_unconfirmed', 'profile'=>$profile];
}

/** Bind labeled TSV fields to nearby values without borrowing text from another column. */
function workerIdentitySpatialNameCandidate(array $image, string $profile): ?array
{
    if ($profile === 'unknown' || empty($image['words']) || !is_array($image['words'])) return null;
    $groups = [];
    foreach ($image['words'] as $word) {
        if (!is_array($word) || !isset($word['line'], $word['text'], $word['left'], $word['top'], $word['width'], $word['height'])) continue;
        $groups[(string)$word['line']][] = $word;
    }
    $lines = [];
    foreach ($groups as $words) {
        usort($words, static fn(array $a, array $b): int => $a['left'] <=> $b['left']);
        $left = min(array_column($words, 'left'));
        $top = min(array_column($words, 'top'));
        $right = max(array_map(static fn(array $w): int => (int)$w['left'] + (int)$w['width'], $words));
        $bottom = max(array_map(static fn(array $w): int => (int)$w['top'] + (int)$w['height'], $words));
        $confidence = array_sum(array_column($words, 'confidence')) / count($words);
        $minConfidence = min(array_column($words, 'confidence'));
        $text = trim(implode(' ', array_column($words, 'text')));
        $lines[] = compact('text', 'left', 'top', 'right', 'bottom', 'confidence', 'minConfidence');
    }
    usort($lines, static fn(array $a, array $b): int => ($a['top'] <=> $b['top']) ?: ($a['left'] <=> $b['left']));
    $labels = [];
    foreach ($lines as $i => $line) {
        $normalized = mb_strtoupper(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $line['text']), 'UTF-8');
        $normalized = trim(preg_replace('/\s+/u', ' ', $normalized));
        $kind = null;
        $pattern = null;
        // Check middle before surname: GITNANG APELYIDO contains APELYIDO.
        if (preg_match('/\b(?:GITNANG APELYIDO|MIDDLE NAME|MIDDLE INITIAL)\b/u', $normalized)) {
            $kind = 'middle'; $pattern = '/^\s*(?:.*?\b)?(?:GITNANG\s+APELYIDO|MIDDLE\s+(?:NAME|INITIAL))(?:\s*[\/|]\s*MIDDLE\s+NAME)?\s*[:\-]?\s*/iu';
        } elseif (preg_match('/\b(?:MGA PANGALAN|MGAIPANGALAN|GIVEN NAMES?|FIRST NAME)\b/u', $normalized)) {
            $kind = 'given'; $pattern = '/^\s*(?:.*?\b)?(?:MGA\s*PANGALAN|MGAIPANGALAN|GIVEN\s+NAMES?|FIRST\s+NAME)(?:\s*[\/|]\s*GIVEN\s+NAMES?)?\s*[:\-]?\s*/iu';
        } elseif (preg_match('/\b(?:APELYIDO|SURNAME|LAST\s*NAME)\b/u', $normalized)) {
            $kind = 'surname'; $pattern = '/^\s*(?:.*?\b)?(?:APELYIDO|SURNAME|LAST\s+NAME)(?:\s*[\/|]\s*LAST\s+NAME)?\s*[:\-]?\s*/iu';
        }
        if ($kind === null || $line['confidence'] < 45) continue;
        $labels[$i] = ['kind'=>$kind, 'pattern'=>$pattern];
    }
    $fields = [];
    foreach ($labels as $i => $label) {
        $line = $lines[$i];
        $same = trim((string)preg_replace($label['pattern'], '', $line['text'], 1));
        if ($same !== '' && $same !== $line['text'] && $line['minConfidence'] >= 50
            && !workerIdentityIsNonPersonLine($same)) {
            $fields[$label['kind']][] = ['value'=>$same, 'confidence'=>$line['confidence']];
            continue;
        }
        $choices = [];
        foreach ($lines as $j => $valueLine) {
            if ($j === $i || isset($labels[$j]) || $valueLine['confidence'] < 45) continue;
            $height = max(1, $line['bottom'] - $line['top']);
            $verticalGap = $valueLine['top'] - $line['bottom'];
            if ($verticalGap < -$height / 2 || $verticalGap > max(65, $height * 3.5)) continue;
            if (abs($valueLine['left'] - $line['left']) > max(80, ($line['right'] - $line['left']) * .8)) continue;
            $value = trim($valueLine['text']);
            if (workerIdentityIsNonPersonLine($value) || count(workerIdentityNameTokens($value)) > 4) continue;
            // A value may not sit inside another labeled column.
            $crossesColumn = false;
            foreach ($labels as $otherIndex => $other) {
                if ($otherIndex === $i) continue;
                $otherLine = $lines[$otherIndex];
                if (abs($otherLine['top'] - $line['top']) <= $height
                    && $otherLine['left'] > $line['left'] && $valueLine['left'] >= $otherLine['left']) {
                    $crossesColumn = true; break;
                }
            }
            if (!$crossesColumn) $choices[] = ['value'=>$value, 'confidence'=>$valueLine['confidence'], 'gap'=>max(0,$verticalGap), 'index'=>$j];
        }
        usort($choices, static fn(array $a, array $b): int => $a['gap'] <=> $b['gap']);
        if (count($choices) === 1 || (count($choices) > 1 && $choices[0]['gap'] + 8 < $choices[1]['gap'])) {
            $fields[$label['kind']][] = $choices[0];
        }
    }
    if (count($fields['surname'] ?? []) !== 1 || count($fields['given'] ?? []) !== 1
        || count($fields['middle'] ?? []) > 1) {
        if (count($fields['surname'] ?? []) > 1 || count($fields['given'] ?? []) > 1) {
            return ['contradiction' => true];
        }
        // If profile is Driver's License, PRC ID, or UMID and no spatial labeled fields were found, look for single-line formatted cardholder name
        if (in_array($profile, ['drivers_license.lto', 'prc.professional_id', 'umid.unified_multi_purpose'], true) && empty($labels)) {
            foreach ($lines as $line) {
                $txt = trim($line['text']);
                if (workerIdentityIsNonPersonLine($txt)) continue;
                $cleanedName = trim((string)preg_replace('/^[^A-Z]*/u', '', $txt));
                if (preg_match('/^([A-Z\s\'-]{2,30}),\s*([A-Z\s\'-]{2,40})$/u', $cleanedName)) {
                    $tokens = workerIdentityNameTokens($cleanedName);
                    if (count($tokens) >= 2 && count($tokens) <= 5 && $line['confidence'] >= 40) {
                        return [
                            'value' => $cleanedName,
                            'labeled' => true,
                            'source' => 'tsv_spatial_components',
                            'confidence' => $line['confidence']
                        ];
                    }
                }
            }
        }
        return null;
    }
    $surname = $fields['surname'][0]; $given = $fields['given'][0];
    $middle = $fields['middle'][0] ?? null;
    $used = array_filter([$surname['index'] ?? null, $given['index'] ?? null, $middle['index'] ?? null], 'is_int');
    if (count($used) !== count(array_unique($used))) return null;
    $value = preg_replace('/\s+/u', ' ', trim($given['value'] . ' ' . ($middle['value'] ?? '') . ' ' . $surname['value']));
    if (workerIdentityIsNonPersonLine($value)) return null;
    $confidences = [$surname['confidence'], $given['confidence']];
    if ($middle) $confidences[] = $middle['confidence'];
    return ['value'=>$value, 'labeled'=>true, 'source'=>'tsv_spatial_components',
        'confidence'=>array_sum($confidences)/count($confidences)];
}

/** Extracts candidate person names from OCR text and supported TSV layouts. */
function workerIdentityExtractNameCandidates(array $ocrImages, string $profile = 'unknown'): array
{
    $candidates = [];
    foreach ($ocrImages as $image) {
        if (!is_array($image) || ($image['status'] ?? '') !== 'ok') continue;
        if (!empty($image['words']) && isset($image['words'][0]['top'])) {
            $spatial = workerIdentitySpatialNameCandidate($image, $profile);
            if ($spatial !== null) {
                if (empty($spatial['contradiction'])) {
                    $candidates[] = $spatial;
                }
                continue;
            }
            // Preserve the passport MRZ, whose delimiters carry the name structure.
            if ($profile === 'passport.td3') {
                foreach (preg_split('/\R/u', (string)($image['text'] ?? '')) ?: [] as $line) {
                    if (preg_match('/(?:\b|(?<=^|[^A-Z0-9]))P<PH[L1I]([A-Z0-9<]+)/i', trim($line), $m)) {
                        $parts = explode('<<', $m[1]);
                        $mrz = trim(str_replace('<', ' ', ($parts[1] ?? '') . ' ' . ($parts[0] ?? '')));
                        if ($mrz !== '') $candidates[] = ['value'=>$mrz,'labeled'=>true,'source'=>'passport_mrz','confidence'=>null];
                    }
                }
                continue;
            }
        }
        $lines = preg_split('/\R/u', (string)($image['text'] ?? '')) ?: [];
        $lineCount = count($lines);
        $lineConfidence = [];
        if (!empty($image['words']) && is_array($image['words'])) {
            $wordLines = [];
            foreach ($image['words'] as $word) {
                if (!is_array($word) || !isset($word['line'], $word['text'])) continue;
                $wordLines[(string)$word['line']][] = $word;
            }
            foreach ($wordLines as $wordLine) {
                usort($wordLine, static fn(array $a,array $b): int => (int)($a['left'] ?? 0) <=> (int)($b['left'] ?? 0));
                $lineConfidence[] = count($wordLine) ? array_sum(array_map(static fn(array $w): float => (float)($w['confidence'] ?? 0), $wordLine))/count($wordLine) : 0;
            }
        }
        $surname = null;
        $given = null;
        $middle = null;

        for ($i = 0; $i < $lineCount; $i++) {
            $line = trim($lines[$i]);
            if ($line === '') continue;
            // Normalize bilingual National ID labels before matching. Tesseract may
            // split slash-separated labels or vary spacing around punctuation.
            $labelLine = mb_strtoupper($line, 'UTF-8');
            $labelLine = preg_replace('/\s*[\/|]\s*/u', ' ', $labelLine);
            $labelLine = preg_replace('/\s+/u', ' ', trim((string)$labelLine));
            $line = $labelLine;
            $candidateConfidence = $lineConfidence[$i] ?? null;

            // 0. Passport MRZ Line detection: P<PHL...
            if (preg_match('/(?:\b|(?<=^|[^A-Z0-9]))P<PH[L1I]([A-Z0-9<]+)/i', $line, $mrzMatch)) {
                $mrzParts = explode('<<', $mrzMatch[1]);
                $mrzSurname = str_replace('<', ' ', $mrzParts[0] ?? '');
                $mrzGiven = str_replace('<', ' ', $mrzParts[1] ?? '');
                $mrzCandidate = trim($mrzGiven . ' ' . $mrzSurname);
                if ($mrzCandidate !== '') {
                    $candidates[] = ['value' => $mrzCandidate, 'labeled' => true, 'source' => 'passport_mrz', 'confidence'=>$candidateConfidence];
                }
                continue;
            }

            // Driver's License / ID formatted: SURNAME, FIRSTNAME [MIDDLENAME]
            // e.g. "SUARNABA, EDUARDO PILLO"
            $cleanedLineName = trim((string)preg_replace('/^[^A-Z]*/u', '', $line));
            if (preg_match('/^([A-Z\s\'-]{2,30}),\s*([A-Z\s\'-]{2,40})$/u', $cleanedLineName, $commaMatch)) {
                $val = trim($commaMatch[0]);
                if (!workerIdentityIsNonPersonLine($val)) {
                    $tokens = workerIdentityNameTokens($val);
                    if (count($tokens) >= 2 && count($tokens) <= 5) {
                        $candidates[] = [
                            'value' => $val,
                            'labeled' => true,
                            'source' => 'comma_formatted_name',
                            'confidence' => $candidateConfidence
                        ];
                        continue;
                    }
                }
            }

            // Driver's License header or stacked label:
            // "Last Name, First Name, Middle Name" (or OCR noise variations of it)
            // followed by cardholder name on next line
            if (preg_match('/(?:LAST\s*NAME.*FIRST\s*NAME|SURNAME.*GIVEN|DRIVER\s*S?\s+LICENSE)/iu', $labelLine)) {
                $next = isset($lines[$i+1]) ? trim($lines[$i+1]) : '';
                $next = trim((string)preg_replace('/^(?:FULL\s*NAME|NAME|PANGALAN)\s*[:\-]?\s*/iu', '', $next));
                if ($next !== '' && !workerIdentityIsNonPersonLine($next)) {
                    $tokens = workerIdentityNameTokens($next);
                    if (count($tokens) >= 2 && count($tokens) <= 5) {
                        $candidates[] = [
                            'value' => $next,
                            'labeled' => true,
                            'source' => 'stacked_driver_license_name',
                            'confidence' => $lineConfidence[$i+1] ?? $candidateConfidence
                        ];
                    }
                }
            }

            // PRC Professional ID cardholder name following header
            if (preg_match('/(?:PROFESSIONAL\s+IDENTIFICATION\s+CARD|BOARD\s+OF\b)/iu', $labelLine)) {
                $next = isset($lines[$i+1]) ? trim($lines[$i+1]) : '';
                $next = trim((string)preg_replace('/^(?:FULL\s*NAME|NAME|PANGALAN)\s*[:\-]?\s*/iu', '', $next));
                if ($next !== '' && !workerIdentityIsNonPersonLine($next)) {
                    $tokens = workerIdentityNameTokens($next);
                    if (count($tokens) >= 2 && count($tokens) <= 5) {
                        $candidates[] = [
                            'value' => $next,
                            'labeled' => true,
                            'source' => 'stacked_prc_name',
                            'confidence' => $lineConfidence[$i+1] ?? $candidateConfidence
                        ];
                    }
                }
            }

            // UMID cardholder name following CRN or header
            if (preg_match('/(?:UNIFIED\s+MULTI\s*PURPOSE|CRN[-:\s]*[0-9]{4}-[0-9]{7})/iu', $labelLine)) {
                $next = isset($lines[$i+1]) ? trim($lines[$i+1]) : '';
                $next = trim((string)preg_replace('/^(?:FULL\s*NAME|NAME|PANGALAN)\s*[:\-]?\s*/iu', '', $next));
                if ($next !== '' && !workerIdentityIsNonPersonLine($next)) {
                    $tokens = workerIdentityNameTokens($next);
                    if (count($tokens) >= 2 && count($tokens) <= 5) {
                        $candidates[] = [
                            'value' => $next,
                            'labeled' => true,
                            'source' => 'stacked_umid_name',
                            'confidence' => $lineConfidence[$i+1] ?? $candidateConfidence
                        ];
                    }
                }
            }

            // 1. Same-line labelled: SURNAME: DELA CRUZ
            if (preg_match('/(?:\b(?:SURNAME|LAST\s*NAME|APELYIDO)\b)(?:\s+LAST\s+NAME)?\s*[:\-]?\s+(.+)$/iu', $line, $m)) {
                $val = trim($m[1]);
                if (!workerIdentityIsNonPersonLine($val)) { $surname = ['value'=>$val,'confidence'=>$candidateConfidence]; continue; }
            }
            if (preg_match('/(?:\b(?:GIVEN\s*NAMES?|FIRST\s*NAME|MGA\s*PANGALAN)\b)(?:\s+GIVEN\s+NAMES?)?\s*[:\-]?\s+(.+)$/iu', $line, $m)) {
                $val = trim($m[1]);
                if (!workerIdentityIsNonPersonLine($val)) { $given = ['value'=>$val,'confidence'=>$candidateConfidence]; continue; }
            }
            if (preg_match('/(?:\b(?:MIDDLE\s*NAME|GITNANG\s*APELYIDO)\b)(?:\s+MIDDLE\s+NAME)?\s*[:\-]?\s+(.+)$/iu', $line, $m)) {
                $val = trim($m[1]);
                if (!workerIdentityIsNonPersonLine($val)) { $middle = ['value'=>$val,'confidence'=>$candidateConfidence]; continue; }
            }
            if (preg_match('/(?:\b(?:FULL\s*NAME|NAME|PANGALAN)\b)\s*[:\-]\s*(.+)$/iu', $line, $m)) {
                $val = trim($m[1]);
                if (!workerIdentityIsNonPersonLine($val)) {
                    $candidates[] = ['value' => $val, 'labeled' => true, 'source' => 'same_line_fullname', 'confidence'=>$candidateConfidence];
                    continue;
                }
            }

            // 2. Multi-line stacked label: Line i is label, Line i+1 is value (e.g. PhilID)
            // Tolerate OCR boundary artifacts around labels
            if (preg_match('/(?:\b(?:SURNAME|LAST\s*NAME|APELYIDO)\b)/iu', $labelLine)
                && !preg_match('/(?:\b(?:GIVEN|FIRST|MIDDLE|GITNANG)\b)/iu', $labelLine)) {
                $next = isset($lines[$i+1]) ? trim($lines[$i+1]) : '';
                if (preg_match('/^(?:LAST\s+NAME|SURNAME)$/iu', $next)) $next=isset($lines[$i+2])?trim($lines[$i+2]):'';
                $cleanNext = trim(preg_replace('/[^A-Za-z\s\'-]/u', ' ', $next));
                $cleanNext = trim(preg_replace('/\s+/u', ' ', $cleanNext));
                if ($cleanNext !== '' && !workerIdentityIsNonPersonLine($cleanNext)) {
                    $surname = ['value'=>$cleanNext,'confidence'=>$lineConfidence[$i+1] ?? $candidateConfidence];
                }
                continue;
            }
            if (preg_match('/(?:\b(?:GIVEN\s*NAMES?|FIRST\s*NAME|MGA\s*PANGALAN)\b)/iu', $labelLine)
                && !preg_match('/(?:\b(?:SURNAME|LAST|MIDDLE|GITNANG|PAMBANSANG)\b)/iu', $labelLine)) {
                $next = isset($lines[$i+1]) ? trim($lines[$i+1]) : '';
                if (preg_match('/^(?:GIVEN\s+NAMES?|FIRST\s+NAME)$/iu', $next)) $next=isset($lines[$i+2])?trim($lines[$i+2]):'';
                $cleanNext = trim(preg_replace('/[^A-Za-z\s\'-]/u', ' ', $next));
                $cleanNext = trim(preg_replace('/\s+/u', ' ', $cleanNext));
                if ($cleanNext !== '' && !workerIdentityIsNonPersonLine($cleanNext)) {
                    $given = ['value'=>$cleanNext,'confidence'=>$lineConfidence[$i+1] ?? $candidateConfidence];
                }
                continue;
            }
            if (preg_match('/(?:\b(?:MIDDLE\s*NAME|GITNANG\s*APELYIDO)\b)/iu', $labelLine)
                && !preg_match('/(?:\b(?:SURNAME|LAST|GIVEN|FIRST)\b)/iu', $labelLine)) {
                $next = isset($lines[$i+1]) ? trim($lines[$i+1]) : '';
                if (preg_match('/^(?:MIDDLE\s+NAME)$/iu', $next)) $next=isset($lines[$i+2])?trim($lines[$i+2]):'';
                $cleanNext = trim(preg_replace('/[^A-Za-z\s\'-]/u', ' ', $next));
                $cleanNext = trim(preg_replace('/\s+/u', ' ', $cleanNext));
                if ($cleanNext !== '' && !workerIdentityIsNonPersonLine($cleanNext)) {
                    $middle = ['value'=>$cleanNext,'confidence'=>$lineConfidence[$i+1] ?? $candidateConfidence];
                }
                continue;
            }
            if (preg_match('/^(?:FULL\s*NAME|NAME|PANGALAN)[:\s]*$/iu', $line)) {
                $next = isset($lines[$i+1]) ? trim($lines[$i+1]) : '';
                if ($next !== '' && !workerIdentityIsNonPersonLine($next)) {
                    $candidates[] = ['value' => $next, 'labeled' => true, 'source' => 'stacked_fullname', 'confidence'=>$lineConfidence[$i+1] ?? $candidateConfidence];
                }
                continue;
            }

            // 3. Unlabelled line analysis
            if (!workerIdentityIsNonPersonLine($line)) {
                $tokens = workerIdentityNameTokens($line);
                if (count($tokens) >= 2 && count($tokens) <= 5) {
                    $candidates[] = ['value' => $line, 'labeled' => false, 'source' => 'unlabeled_line', 'confidence'=>$candidateConfidence];
                }
            }
        }

        if ($surname !== null && $given !== null) {
            $assembled = $given['value'] . (!empty($middle['value']) ? ' ' . $middle['value'] : '') . ' ' . $surname['value'];
            if (workerIdentityIsNonPersonLine($assembled)) continue;
            $confidences=array_filter([$given['confidence']??null,$middle['confidence']??null,$surname['confidence']??null],static fn($v)=>is_numeric($v));
            $candidates[] = ['value' => $assembled, 'labeled' => true, 'source' => 'assembled_components',
                'confidence'=>$confidences ? array_sum($confidences)/count($confidences) : null];
        }
    }
    return $candidates;
}

/** Display hint only; OCR lines are not proof that the text is a legal name. */
function workerIdentityOcrNameHint(array $ocrImages, ?array $nameComparison = null): ?string
{
    if (is_array($nameComparison) && !empty($nameComparison['candidate'])) {
        return mb_substr(trim((string)$nameComparison['candidate']), 0, 100);
    }
    if (workerIdentityDetectSchoolId($ocrImages)) {
        return null; // Never display university/school name as person name hint
    }
    $candidates = workerIdentityExtractNameCandidates($ocrImages);
    foreach ($candidates as $cand) {
        if ($cand['labeled'] && (!is_numeric($cand['confidence'] ?? null) || (float)$cand['confidence'] >= 30)) {
            return mb_substr(trim($cand['value']), 0, 100);
        }
    }
    return null;
}

/** Only OCR checks on a passing-quality, supported image consume an attempt. */
function workerIdentityPrecheckAttemptEligible(string $ocrStatus, bool $photoQualityPassed): bool
{
    return $photoQualityPassed && in_array($ocrStatus, ['ok', 'unreadable'], true);
}

/** Keep editable name and document type out of the key so they cannot reset the session limit. */
function workerIdentityPrecheckAttemptKey(int $workerId, string $evidenceKind): string
{
    return hash('sha256', $workerId . '|' . $evidenceKind);
}

/** Exact names are only claimed when first, surname and any supplied middle names agree. */
function workerIdentityCompareName(string $registeredName, array $ocrImages, string $selectedDocumentType = ''): array
{
    $registered = workerIdentityNameTokens($registeredName);
    if (count($registered) < 2) {
        return ['status' => 'unable_to_determine', 'reason' => 'registered_name_incomplete', 'candidate' => null, 'source' => null];
    }

    $isSchoolId = workerIdentityDetectSchoolId($ocrImages);
    // The holder's name is taken from the front/data page. Back-side text may
    // contain issuers, guarantors, or references and must not win comparison.
    if (isset($ocrImages['front']) && is_array($ocrImages['front'])) $ocrImages = ['front'=>$ocrImages['front']];
    $classification = workerIdentityClassifyDocument($ocrImages, $selectedDocumentType);
    if (($classification['status'] ?? '') === 'mismatch') {
        return [
            'status' => 'unable_to_determine',
            'reason' => 'document_type_mismatch',
            'candidate' => null,
            'source' => null
        ];
    }
    $profile = ($classification['status'] ?? '') === 'match' ? (string)($classification['profile'] ?? 'unknown') : 'unknown';
    $candidates = array_values(array_filter(workerIdentityExtractNameCandidates($ocrImages, $profile),
        static fn(array $candidate): bool => !empty($candidate['labeled'])
            && (!is_numeric($candidate['confidence'] ?? null) || (float)$candidate['confidence'] >= 30)));
    if (empty($candidates)) {
        return [
            'status' => 'unable_to_determine',
            'reason' => $isSchoolId ? 'unsupported_school_id' : 'no_reliable_name_text',
            'candidate' => null,
            'source' => null
        ];
    }

    $registeredFirst = $registered[0];
    $registeredLast = end($registered);
    $registeredMiddle = array_slice($registered, 1, -1);

    $possible = false;
    $possibleCandidate = null;
    $clearMismatch = false;
    $mismatchCandidate = null;
    $matchedCandidate = null;

    foreach ($candidates as $candidate) {
        $candidatePossible = false;
        $candidateClearMismatch = false;
        $value = $candidate['value'];
        if (str_contains($value, ',')) {
            [$family, $given] = array_map('trim', explode(',', $value, 2));
            $value = $given . ' ' . $family;
        }
        $tokens = workerIdentityNameTokens($value);
        if (count($tokens) < 2) continue;

        // Support both standard order (First Last) and reversed order (Last First)
        $orders = [
            ['first' => $tokens[0], 'last' => end($tokens), 'middle' => array_slice($tokens, 1, -1)],
            ['first' => end($tokens), 'last' => $tokens[0], 'middle' => array_slice(array_reverse($tokens), 1, -1)],
        ];

        foreach ($orders as $order) {
            $first = $order['first'];
            $last = $order['last'];
            $middleOcr = $order['middle'];

            $firstExact = ($first === $registeredFirst);
            $lastExact = ($last === $registeredLast);
            $firstNear = $firstExact || (mb_strlen($first) >= 4 && mb_strlen($registeredFirst) >= 4 && levenshtein($first, $registeredFirst) <= 1);
            $lastNear = $lastExact || (mb_strlen($last) >= 4 && mb_strlen($registeredLast) >= 4 && levenshtein($last, $registeredLast) <= 1);

            if ($firstExact && $lastExact) {
                // Both first and last names agree
                if ((!$registeredMiddle) || ($registeredMiddle && $middleOcr && $registeredMiddle === $middleOcr)) {
                    $matchedCandidate ??= $candidate;
                    continue 2; // Evaluate other explicit name evidence for contradictions.
                }
                // Check if one has middle initial and other has full middle name
                $initialsMatch = count($registeredMiddle) > 0 && count($registeredMiddle) === count($middleOcr);
                $shorter = min(count($registeredMiddle), count($middleOcr));
                for ($mIdx = 0; $mIdx < $shorter; $mIdx++) {
                    $regM = $registeredMiddle[$mIdx];
                    $ocrM = $middleOcr[$mIdx];
                    if ($regM === $ocrM) continue;
                    if (mb_strlen($regM) === 1 && mb_substr($ocrM, 0, 1) === $regM) continue;
                    if (mb_strlen($ocrM) === 1 && mb_substr($regM, 0, 1) === $ocrM) continue;
                    $initialsMatch = false;
                    break;
                }
                if ($initialsMatch) {
                    $matchedCandidate ??= $candidate;
                    continue 2; // A second explicit source may disagree with this one.
                }
                $candidatePossible = true;
            } elseif ($firstNear && $lastNear) {
                $candidatePossible = true;
            } elseif ($candidate['labeled']) {
                $candidateClearMismatch = true;
            }
        }
        if ($candidatePossible) { $possible = true; $possibleCandidate ??= $candidate; }
        if ($candidateClearMismatch) { $clearMismatch = true; $mismatchCandidate ??= $candidate; }
    }

    if ($matchedCandidate !== null && ($possible || $clearMismatch)) return [
        'status' => 'possible_match',
        'reason' => 'multiple_name_evidence_conflicts',
        'candidate' => $matchedCandidate['value'],
        'source' => $matchedCandidate['source'] ?? 'ocr'
    ];
    if ($matchedCandidate !== null) return [
        'status' => 'match',
        'reason' => 'name_components_agree',
        'candidate' => $matchedCandidate['value'],
        'source' => $matchedCandidate['source'] ?? 'ocr'
    ];
    if ($possible) return [
        'status' => 'possible_match',
        'reason' => 'name_variation_or_ocr_uncertainty',
        'candidate' => $possibleCandidate['value'] ?? ($candidates[0]['value'] ?? null),
        'source' => $possibleCandidate['source'] ?? 'ocr'
    ];
    if ($clearMismatch) return [
        'status' => 'mismatch',
        'reason' => 'labeled_name_differs',
        'candidate' => $mismatchCandidate['value'] ?? ($candidates[0]['value'] ?? null),
        'source' => $mismatchCandidate['source'] ?? 'labeled'
    ];
    return [
        'status' => 'unable_to_determine',
        'reason' => $isSchoolId ? 'unsupported_school_id' : 'no_reliable_name_text',
        'candidate' => null,
        'source' => null
    ];
}

/** Thresholds are review heuristics, not identity or document-authenticity tests. */
function workerIdentityImageQuality(string $relativePath, string $ocrStatus, array $overrides = []): array
{
    $limits = array_merge(['min_width'=>600,'min_height'=>300,'min_brightness'=>65,
        'max_brightness'=>245,'min_edge'=>7.0,'max_pixels'=>12000000], $overrides);

    $path = null;
    $cleanRel = str_replace('\\', '/', $relativePath);
    if (is_file($relativePath) && (str_contains($cleanRel, '/storage/private/') || str_contains($cleanRel, '/assets/uploads/verifications/'))) {
        $path = realpath($relativePath) ?: $relativePath;
    } else {
        try { $path = profileUploadFile($relativePath, 'verifications'); }
        catch (DomainException $error) { return ['status'=>'invalid','reasons'=>['file_unavailable']]; }
    }
    $bytesOnDisk=filesize($path);
    if ($bytesOnDisk===false || $bytesOnDisk>MAX_UPLOAD_BYTES)
        return ['status'=>'invalid','reasons'=>['file_too_large']];
    $info = @getimagesize($path);
    if (!is_array($info) || !in_array($info['mime'] ?? '', ['image/png','image/jpeg'], true))
        return ['status'=>'invalid','reasons'=>['invalid_image']];
    [$width,$height] = $info;
    $result = ['status'=>'pass','width'=>$width,'height'=>$height,'reasons'=>[]];

    // Orientation-independent dimension check (supports both portrait and landscape captures)
    $shortEdge = min($width, $height);
    $longEdge = max($width, $height);
    $reqLong = max((int)($limits['min_width'] ?? 600), (int)($limits['min_height'] ?? 300));
    $reqShort = min((int)($limits['min_width'] ?? 600), (int)($limits['min_height'] ?? 300));
    if ($longEdge < $reqLong || $shortEdge < $reqShort) {
        $result['reasons'][] = 'small_dimensions';
    }

    // Flag extreme aspect ratio crops
    $aspect = $longEdge / max(1, $shortEdge);
    if ($aspect > 3.5) {
        $result['reasons'][] = 'extreme_aspect_ratio';
    }

    if ($width * $height > $limits['max_pixels'] || !function_exists('imagecreatefromstring')) {
        $result['status']='unavailable'; $result['reasons'][]='pixel_screening_unavailable';
        return $result;
    }
    $bytes = file_get_contents($path);
    $source = $bytes === false ? false : @imagecreatefromstring($bytes);
    if ($source === false) return ['status'=>'invalid','width'=>$width,'height'=>$height,'reasons'=>['invalid_image']];
    $sample = imagecreatetruecolor(96, 96);
    if ($sample === false) { imagedestroy($source); $result['status']='unavailable'; $result['reasons'][]='pixel_screening_unavailable'; return $result; }
    imagecopyresampled($sample,$source,0,0,0,0,96,96,$width,$height);

    // Sharpness and blur metric via Laplacian variance on normalized 400px grayscale
    $laplacianVariance = null;
    if (function_exists('imageconvolution') && function_exists('imagefilter')) {
        $sampleW = min(400, $width);
        $sampleH = (int)round($height * ($sampleW / $width));
        if ($sampleW >= 10 && $sampleH >= 10) {
            $convImg = imagecreatetruecolor($sampleW, $sampleH);
            if ($convImg !== false) {
                imagecopyresampled($convImg, $source, 0, 0, 0, 0, $sampleW, $sampleH, $width, $height);
                imagefilter($convImg, IMG_FILTER_GRAYSCALE);
                $lapMatrix = [
                    [0, 1, 0],
                    [1, -4, 1],
                    [0, 1, 0]
                ];
                imageconvolution($convImg, $lapMatrix, 1, 128);
                $sqDiff = 0.0;
                $pixCount = ($sampleW - 2) * ($sampleH - 2);
                for ($cy = 1; $cy < $sampleH - 1; $cy++) {
                    for ($cx = 1; $cx < $sampleW - 1; $cx++) {
                        $val = imagecolorat($convImg, $cx, $cy) & 0xFF;
                        $diff = $val - 128;
                        $sqDiff += $diff * $diff;
                    }
                }
                imagedestroy($convImg);
                $laplacianVariance = round($sqDiff / max(1, $pixCount), 2);
                $result['laplacian_variance'] = $laplacianVariance;
            }
        }
    }
    imagedestroy($source);
    $sum=0.0; $edge=0.0; $previous=[];
    for ($y=0;$y<96;$y++) {
        $row=[];
        for ($x=0;$x<96;$x++) {
            $rgb=imagecolorat($sample,$x,$y);
            $luma=(0.2126*(($rgb>>16)&255))+(0.7152*(($rgb>>8)&255))+(0.0722*($rgb&255));
            $row[]=$luma; $sum+=$luma;
            if ($x) $edge+=abs($luma-$row[$x-1]);
            if ($y) $edge+=abs($luma-$previous[$x]);
        }
        $previous=$row;
    }
    imagedestroy($sample);
    $brightness=$sum/(96*96); $edgeScore=$edge/(2*96*95);
    $result['mean_brightness']=round($brightness,1);
    $result['edge_score']=round($edgeScore,1);
    if ($brightness < $limits['min_brightness']) $result['reasons'][]='too_dark';
    if ($brightness > $limits['max_brightness']) $result['reasons'][]='overexposed';

    $isSevereBlur = ($laplacianVariance !== null && $laplacianVariance < 10.0 && $ocrStatus === 'unreadable');
    $isPossibleBlur = ($laplacianVariance !== null ? $laplacianVariance < 35.0 : $edgeScore < $limits['min_edge']);

    if ($isPossibleBlur) $result['reasons'][] = 'possible_blur';
    if ($isSevereBlur) $result['reasons'][] = 'severe_blur';
    if ($ocrStatus === 'unreadable') $result['reasons'][]='ocr_unreadable';
    if ($result['reasons']) $result['status']='warning';
    return $result;
}

/** Human-readable actionable label mapping for review advisory codes. */
function workerIdentityReasonLabel(string $reason): string
{
    $labels = [
        'preliminary_checks_clear' => 'Preliminary checks clear',
        'name_components_agree' => 'Document name matches registered applicant',
        'name_variation_or_ocr_uncertainty' => 'Name partially matched; manual review required',
        'labeled_name_differs' => 'Document name differs from registered applicant',
        'no_reliable_name_text' => 'No reliable applicant name text detected',
        'unsupported_school_id' => 'Unsupported document: school/student ID detected (government-issued ID required)',
        'possible_document_type_mismatch' => 'Document type may not match selection',
        'document_type_mismatch' => 'Document type does not match selection',
        'document_type_verified' => 'Document type confirmed',
        'severe_blur' => 'Severely blurred ID photo (unreadable)',
        'registered_name_incomplete' => 'Applicant account name is incomplete',
        'image_quality_warning' => 'Image quality requires reviewer inspection',
        'small_dimensions' => 'Low resolution (dimensions below standard)',
        'extreme_aspect_ratio' => 'Unusual aspect ratio (cropped image)',
        'possible_blur' => 'Possible blur detected',
        'too_dark' => 'Insufficient lighting / too dark',
        'overexposed' => 'Excessive glare or overexposure',
        'ocr_unreadable' => 'Document text could not be read',
        'same_image_other_worker' => 'Exact duplicate image matches another worker application',
        'same_worker_resubmission' => 'Previous submission match from same worker',
        'multiple_pending_same_worker' => 'Multiple pending submissions for worker',
        'recent_scan_limit_reached' => 'Recent duplicate scan limit reached',
        'id_image_unreadable_or_invalid' => 'ID image is unreadable or invalid',
        'correction_limit_reached' => 'Two worker correction rounds completed; administrator review required',
        'correction_limit_reached' => 'Two worker correction rounds completed; administrator review required',
        'ocr_processing_error' => 'OCR processing encountered an engine error',
    ];
    return $labels[$reason] ?? ucfirst(str_replace('_', ' ', $reason));
}

/** Bounded comparison; hashes and identities of other workers are never persisted. */
function workerIdentityDuplicateSignals(PDO $pdo, int $workerId, string $group, array $currentPaths): array
{
    $current=[];
    foreach ($currentPaths as $kind=>$relative) {
        try {
            $path=profileUploadFile($relative,'verifications');
            $size=filesize($path);
            if ($size===false || $size>MAX_UPLOAD_BYTES) continue;
            $current[$kind]=['size'=>$size,'hash'=>hash_file('sha256',$path)];
        }
        catch (DomainException $error) { continue; }
    }
    $query=$pdo->prepare("SELECT worker_id,submission_group,evidence_kind,file_path,status FROM worker_verifications
        WHERE submission_group IS NOT NULL AND evidence_kind IN ('front','back')
          AND NOT (worker_id=? AND submission_group=?) ORDER BY id DESC LIMIT 101");
    $query->execute([$workerId,$group]);
    $rows=$query->fetchAll(PDO::FETCH_ASSOC);
    $limited=count($rows)>100;
    $cross=false; $same=false; $otherPending=false;
    foreach (array_slice($rows,0,100) as $row) {
        if ((int)$row['worker_id']===$workerId && $row['status']==='pending') $otherPending=true;
        if (!isset($current[$row['evidence_kind']])) continue;
        try {
            $path=profileUploadFile($row['file_path'],'verifications');
            $size=filesize($path);
            if ($size===false || $size>MAX_UPLOAD_BYTES || $size!==$current[$row['evidence_kind']]['size']) continue;
            $hash=hash_file('sha256',$path);
        }
        catch (DomainException $error) { continue; }
        if (hash_equals($current[$row['evidence_kind']]['hash'], $hash)) {
            if ((int)$row['worker_id']===$workerId) $same=true; else $cross=true;
        }
    }
    $signals=[];
    if ($cross) $signals[]='same_image_other_worker';
    if ($same) $signals[]='same_worker_resubmission';
    if ($otherPending) $signals[]='multiple_pending_same_worker';
    if ($limited) $signals[]='recent_scan_limit_reached';
    return ['possible_duplicate'=>$cross || $otherPending,'signals'=>$signals,'scan_complete'=>!$limited];
}

function workerIdentityAutomatedAssessment(string $name, array $ocrImages, array $quality, array $duplicate, string $selectedDocumentType = ''): array
{
    $nameResult = workerIdentityCompareName($name, $ocrImages, $selectedDocumentType);
    $docTypeResult = workerIdentityClassifyDocument($ocrImages, $selectedDocumentType);
    $isSchoolId = ($docTypeResult['detected'] ?? '') === 'school_id' || workerIdentityDetectSchoolId($ocrImages);

    $reasons = [];
    $failure = false;
    $unreadable = false;
    $qualityWarning = false;
    $strongQualityFailure = false;
    $hasSevereBlur = false;

    foreach ($ocrImages as $kind => $image) {
        if (!is_array($image)) continue;
        $status = $image['status'] ?? 'engine_error';
        if (in_array($status, ['engine_error', 'engine_unavailable', 'timeout', 'file_unavailable', 'output_too_large'], true)) $failure = true;
        if (in_array($status, ['unreadable', 'unsupported_image'], true)) $unreadable = true;
        $imageQuality = $quality[$kind] ?? [];
        if (($imageQuality['status'] ?? 'unavailable') !== 'pass') $qualityWarning = true;
        
        $reasonsList = $imageQuality['reasons'] ?? [];
        if (in_array('severe_blur', $reasonsList, true)) $hasSevereBlur = true;

        $physicalSignals = array_intersect($reasonsList,
            ['small_dimensions', 'extreme_aspect_ratio', 'possible_blur', 'severe_blur', 'too_dark', 'overexposed']);
        if (($imageQuality['status'] ?? '') === 'invalid'
            || ($status === 'unreadable' && count($physicalSignals) > 0)
            || count($physicalSignals) > 1) {
            $strongQualityFailure = true;
        }
    }

    if ($failure) {
        // Transient engine failure or timeout: never classify as fraud or mismatch
        $decision = 'processing_failed';
        $reasons[] = 'ocr_processing_error';
    } elseif ($selectedDocumentType !== '' && $isSchoolId) {
        // Confident unsupported school ID submitted under a recognized government type
        $decision = 'resubmission_recommended';
        $reasons[] = 'unsupported_school_id';
    } elseif ($docTypeResult['status'] === 'mismatch') {
        // Confident document type mismatch (multiple positive conflicting indicators)
        $decision = 'resubmission_recommended';
        $reasons[] = $docTypeResult['reason'];
    } elseif ($hasSevereBlur && $unreadable && !$duplicate['possible_duplicate']) {
        // Confident severe blur with unreadable text: triggers re-upload
        $decision = 'resubmission_recommended';
        $reasons[] = 'severe_blur';
    } elseif ($strongQualityFailure && !$isSchoolId && !$duplicate['possible_duplicate']) {
        $decision = 'resubmission_recommended';
        $reasons[] = 'id_image_unreadable_or_invalid';
    } elseif ($nameResult['status'] === 'match' && !$qualityWarning && !$duplicate['possible_duplicate'] && $duplicate['scan_complete'] && !$isSchoolId && $docTypeResult['status'] !== 'mismatch') {
        $decision = 'prechecks_passed';
        $reasons[] = 'preliminary_checks_clear';
    } else {
        // Inconclusive / uncertain / name mismatch / duplicates -> Manual Review
        $decision = 'needs_manual_review';
        if ($isSchoolId) $reasons[] = 'unsupported_school_id';
        if ($nameResult['status'] !== 'match') $reasons[] = $nameResult['reason'];
        if ($docTypeResult['status'] === 'mismatch') $reasons[] = $docTypeResult['reason'];
        if ($qualityWarning || $unreadable) $reasons[] = 'image_quality_warning';
        foreach ($duplicate['signals'] as $signal) $reasons[] = $signal;
    }

    return [
        'version' => 1,
        'recommendation' => $decision,
        'reasons' => array_values(array_unique($reasons)),
        'name' => $nameResult,
        'document_type' => $docTypeResult,
        'duplicate' => $duplicate,
        'image_quality' => $quality
    ];
}

function runWorkerIdentityAutomatedChecks(PDO $pdo, int $workerId, string $group): bool
{
    if ($workerId < 1 || !preg_match('/^[a-f0-9]{32}$/D',$group)) throw new InvalidArgumentException('Invalid identity precheck request.');
    $query=$pdo->prepare("SELECT u.name FROM worker_profiles wp JOIN users u ON u.id=wp.user_id AND u.role='worker' WHERE wp.id=?");
    $query->execute([$workerId]); $name=$query->fetchColumn();
    if ($name===false) throw new DomainException('Identity submission is unavailable.');
    $query=$pdo->prepare('SELECT status,ocr_results FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?');
    $query->execute([$workerId,$group]); $precheck=$query->fetch(PDO::FETCH_ASSOC);
    if (!$precheck || !in_array($precheck['status'],['ready_for_review','needs_resubmission'],true))
        throw new DomainException('OCR has not completed for this submission.');
    $ocr=json_decode((string)$precheck['ocr_results'],true,512,JSON_THROW_ON_ERROR);
    if (!is_array($ocr) || !isset($ocr['images']) || !is_array($ocr['images'])) throw new DomainException('OCR results are unavailable.');
    if (isset($ocr['automated_checks'])) return false;
    $query=$pdo->prepare('SELECT evidence_kind,file_path,document_type,status FROM worker_verifications WHERE worker_id=? AND submission_group=? ORDER BY id');
    $query->execute([$workerId,$group]); $rows=$query->fetchAll(PDO::FETCH_ASSOC);
    $paths=[];
    $selectedType = '';
    foreach ($rows as $row) {
        if ($row['status']!=='pending') throw new DomainException('Identity submission is no longer pending.');
        if (in_array($row['evidence_kind'],['front','back'],true)) {
            $paths[$row['evidence_kind']]=$row['file_path'];
            if ($row['evidence_kind']==='front' && !empty($row['document_type'])) {
                $selectedType = (string)$row['document_type'];
            }
        }
    }
    if (!isset($paths['front'])) throw new DomainException('Identity submission is incomplete.');
    $quality=[];
    foreach ($paths as $kind=>$path) $quality[$kind]=workerIdentityImageQuality($path,(string)($ocr['images'][$kind]['status'] ?? 'unreadable'));
    $duplicate=workerIdentityDuplicateSignals($pdo,$workerId,$group,$paths);
    $assessment=workerIdentityAutomatedAssessment((string)$name,$ocr['images'],$quality,$duplicate,$selectedType);
    return saveWorkerIdentityAutomatedChecks($pdo,$workerId,$group,$assessment);
}
