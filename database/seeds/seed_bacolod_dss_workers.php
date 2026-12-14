<?php
declare(strict_types=1);

/**
 * Local development fixture for map and DSS demonstrations.
 *
 * This script is CLI-only and is deliberately restricted to
 * skilledworker_backupdb on MySQL port 3307. It creates fictional accounts,
 * synthetic service evidence and synthetic completed-job/review history.
 * It does not create identity documents or alter catalog pricing.
 *
 * Usage:
 *   php database/seeds/seed_bacolod_dss_workers.php
 *   php database/seeds/seed_bacolod_dss_workers.php --verify
 *   php database/seeds/seed_bacolod_dss_workers.php --reset
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const DSS_SEED_MARKER = 'DEMO_DSS_BACOLOD:';
const DSS_SEED_PASSWORD_HASH = '$2y$10$w9ssnC02vDvQyuJcqvUkm.uhZucVwtz1JZOTh/3jJjFsa8ulT.nZC';

$root = dirname(__DIR__, 2);
require_once $root . '/includes/db.php';
if (session_status() === PHP_SESSION_NONE && is_writable(sys_get_temp_dir())) {
    // The DSS helper chain loads the web authentication bootstrap. Keep its
    // empty CLI session in the writable OS temp folder instead of XAMPP's
    // web-only session directory.
    @ini_set('session.save_path', sys_get_temp_dir());
}

function dssSeedWorkers(): array
{
    return [
        [
            'name' => 'Ramon Villanueva', 'slug' => 'ramon.villanueva', 'barangay' => 'Villamonte',
            'lat' => 10.6713, 'lng' => 122.9631, 'services' => ['plumbing', 'electrical', 'carpentry'],
            'tier' => 'upper_mid', 'rating' => 4.96, 'reviews' => 52, 'jobs' => 64, 'experience' => 11, 'online' => true,
        ],
        [
            'name' => 'Carlo Mendoza', 'slug' => 'carlo.mendoza', 'barangay' => 'Mandalagan',
            'lat' => 10.6952, 'lng' => 122.9647, 'services' => ['electrical', 'rac', 'plumbing'],
            'tier' => 'mid', 'rating' => 4.91, 'reviews' => 44, 'jobs' => 51, 'experience' => 8, 'online' => false,
        ],
        [
            'name' => 'Maricel Soriano', 'slug' => 'maricel.soriano', 'barangay' => 'Taculing',
            'lat' => 10.6489, 'lng' => 122.9532, 'services' => ['cleaning', 'painting', 'gardening'],
            'tier' => 'mid', 'rating' => 4.88, 'reviews' => 39, 'jobs' => 46, 'experience' => 7, 'online' => true,
        ],
        [
            'name' => 'Dante Alcantara', 'slug' => 'dante.alcantara', 'barangay' => 'Estefania',
            'lat' => 10.6785, 'lng' => 122.9862, 'services' => ['carpentry', 'painting', 'moving'],
            'tier' => 'mid', 'rating' => 4.84, 'reviews' => 33, 'jobs' => 38, 'experience' => 9, 'online' => false,
        ],
        [
            'name' => 'Jomar Bautista', 'slug' => 'jomar.bautista', 'barangay' => 'Singcang-Airport',
            'lat' => 10.6425, 'lng' => 122.9368, 'services' => ['plumbing', 'cleaning', 'moving'],
            'tier' => 'budget', 'rating' => 4.15, 'reviews' => 7, 'jobs' => 9, 'experience' => 3, 'online' => true,
        ],
        [
            'name' => 'Erwin Magbanua', 'slug' => 'erwin.magbanua', 'barangay' => 'Mansilingan',
            'lat' => 10.6358, 'lng' => 122.9874, 'services' => ['rac', 'electrical', 'painting'],
            'tier' => 'upper_mid', 'rating' => 4.93, 'reviews' => 47, 'jobs' => 55, 'experience' => 12, 'online' => false,
        ],
        [
            'name' => 'Liza Navarro', 'slug' => 'liza.navarro', 'barangay' => 'Bata',
            'lat' => 10.7061, 'lng' => 122.9602, 'services' => ['cleaning', 'gardening', 'moving'],
            'tier' => 'budget', 'rating' => 4.72, 'reviews' => 21, 'jobs' => 25, 'experience' => 5, 'online' => true,
        ],
        [
            'name' => 'Noel Castaneda', 'slug' => 'noel.castaneda', 'barangay' => 'Alijis',
            'lat' => 10.6305, 'lng' => 122.9571, 'services' => ['carpentry', 'painting', 'plumbing'],
            'tier' => 'budget', 'rating' => 4.65, 'reviews' => 16, 'jobs' => 19, 'experience' => 5, 'online' => false,
        ],
        [
            // The supplied longitude fell outside the authoritative Bacolod
            // boundary. This nearby point is within the Granada service area.
            'name' => 'Allan Gamboa', 'slug' => 'allan.gamboa', 'barangay' => 'Granada',
            'lat' => 10.6800, 'lng' => 123.0150, 'services' => ['electrical', 'rac', 'carpentry'],
            'tier' => 'mid', 'rating' => 4.89, 'reviews' => 36, 'jobs' => 42, 'experience' => 8, 'online' => true,
        ],
        [
            'name' => 'Rico Fernandez', 'slug' => 'rico.fernandez', 'barangay' => 'Sum-ag',
            'lat' => 10.5947, 'lng' => 122.9278, 'services' => ['gardening', 'moving', 'cleaning'],
            'tier' => 'budget', 'rating' => 3.95, 'reviews' => 4, 'jobs' => 5, 'experience' => 2, 'online' => false,
        ],
    ];
}

function dssSeedServiceCodes(): array
{
    return [
        'plumbing' => 'catalog_2026_plumbing_repair',
        'electrical' => 'catalog_2026_electrical_repair',
        'cleaning' => 'catalog_2026_general_cleaning',
        'carpentry' => 'catalog_2026_carpentry_repair',
        'painting' => 'catalog_2026_interior_painting',
        'rac' => 'catalog_2026_aircon_cleaning',
        'gardening' => 'catalog_2026_garden_lawn_maintenance',
        'moving' => 'catalog_2026_moving_assistance',
    ];
}

function dssSeedLoadServices(PDO $pdo): array
{
    $codes = dssSeedServiceCodes();
    $marks = implode(',', array_fill(0, count($codes), '?'));
    $query = $pdo->prepare("SELECT s.*, c.name AS category_name, c.is_active AS category_active
        FROM service_catalog s JOIN categories c ON c.id=s.category_id
        WHERE s.service_code IN ($marks)");
    $query->execute(array_values($codes));
    $byCode = [];
    foreach ($query->fetchAll() as $service) {
        $byCode[(string)$service['service_code']] = $service;
    }
    $out = [];
    foreach ($codes as $key => $code) {
        $service = $byCode[$code] ?? null;
        if (!$service || !(int)$service['is_active'] || !(int)$service['available_for_new_bookings']
            || !(int)$service['category_active'] || $service['reference_status'] !== 'validated'
            || !is_numeric($service['reference_price_lower']) || !is_numeric($service['reference_price_upper'])
            || (float)$service['reference_price_lower'] <= 0
            || (float)$service['reference_price_upper'] <= (float)$service['reference_price_lower']
            || trim((string)$service['reference_price_unit']) === '') {
            throw new RuntimeException("Catalog service {$code} is not active with a validated price range.");
        }
        if (WorkerSpecificServiceManagement::isServiceRestrictedForRollout($pdo, $service)) {
            throw new RuntimeException("Catalog service {$code} is restricted for rollout.");
        }
        $out[$key] = $service;
    }
    return $out;
}

function dssSeedTierFraction(string $tier): float
{
    return match ($tier) {
        'budget' => 0.22,
        'mid' => 0.52,
        'upper_mid' => 0.78,
        default => throw new InvalidArgumentException('Unknown demo price tier.'),
    };
}

function dssSeedPrice(array $service, string $tier): float
{
    $lowerCents = (int)round((float)$service['reference_price_lower'] * 100);
    $upperCents = (int)round((float)$service['reference_price_upper'] * 100);
    if ($upperCents - $lowerCents < 2) {
        throw new RuntimeException('A validated price range is too narrow to place a price strictly inside it.');
    }
    $fraction = dssSeedTierFraction($tier);
    $cents = (int)round($lowerCents + (($upperCents - $lowerCents) * $fraction));
    $cents = max($lowerCents + 1, min($upperCents - 1, $cents));
    return $cents / 100;
}

function dssSeedReviewRatings(float $target, int $count): array
{
    // Integer-star reviews cannot produce every requested decimal average.
    // Preserve the review count and choose the closest possible integer total.
    $sum = (int)round($target * $count, 0, PHP_ROUND_HALF_UP);
    $fiveStars = $sum - (4 * $count);
    if ($fiveStars < 0 || $fiveStars > $count) {
        throw new RuntimeException('A requested rating cannot be represented using 4- and 5-star sample reviews.');
    }
    return array_merge(array_fill(0, $fiveStars, 5), array_fill(0, $count - $fiveStars, 4));
}

function dssSeedEmail(array $worker): string
{
    return $worker['slug'] . '.dss.demo@example.com';
}

function dssSeedRequestKey(array $worker, int $jobNumber): string
{
    return md5(DSS_SEED_MARKER . dssSeedEmail($worker) . ':job:' . $jobNumber);
}

function dssSeedMarkerText(string $suffix): string
{
    return DSS_SEED_MARKER . ' synthetic development fixture; ' . $suffix;
}

function dssSeedBio(array $worker): string
{
    return dssSeedMarkerText('fictional sample worker profile; no real identity document is stored.')
        . ' Local service area: Brgy. ' . $worker['barangay'] . ', Bacolod City.';
}

function dssSeedCheckDatabase(PDO $pdo): void
{
    $row = $pdo->query('SELECT DATABASE() AS db_name, @@port AS mysql_port')->fetch();
    if (!is_array($row) || ($row['db_name'] ?? null) !== 'skilledworker_backupdb'
        || (int)($row['mysql_port'] ?? 0) !== 3307) {
        throw new RuntimeException('Refusing to run: the connection must be skilledworker_backupdb on MySQL port 3307.');
    }
}

function dssSeedRequireSchema(PDO $pdo): void
{
    $needed = [
        'worker_specific_services.is_active',
        'worker_specific_service_credentials.credential_fingerprint',
        'service_catalog.available_for_new_bookings',
        'service_catalog.reference_status',
        'reviews.reviewer_role',
        'bookings.request_key',
    ];
    foreach ($needed as $qualified) {
        [$table, $column] = explode('.', $qualified, 2);
        $query = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $query->execute([$table, $column]);
        if ((int)$query->fetchColumn() !== 1) {
            throw new RuntimeException("Required schema field {$qualified} is unavailable; no seed changes were made.");
        }
    }
}

function dssSeedGetAccounts(PDO $pdo): array
{
    $query = $pdo->prepare('SELECT id, role, is_active FROM users WHERE email=? LIMIT 1');
    $profile = $pdo->prepare('SELECT * FROM worker_profiles WHERE user_id=? LIMIT 1');
    $accounts = [];
    foreach (dssSeedWorkers() as $worker) {
        $email = dssSeedEmail($worker);
        $query->execute([$email]);
        $user = $query->fetch();
        if (!$user) {
            $accounts[$email] = ['worker' => $worker, 'user' => null, 'profile' => null];
            continue;
        }
        if ($user['role'] !== 'worker') {
            throw new RuntimeException("Reserved demo email {$email} is already used by a non-worker account.");
        }
        $profile->execute([(int)$user['id']]);
        $workerProfile = $profile->fetch();
        if (!$workerProfile || !str_starts_with((string)$workerProfile['bio'], DSS_SEED_MARKER)) {
            throw new RuntimeException("Reserved demo email {$email} exists without the seed ownership marker; refusing to modify it.");
        }
        $accounts[$email] = ['worker' => $worker, 'user' => $user, 'profile' => $workerProfile];
    }
    return $accounts;
}

function dssSeedEnsureCustomers(PDO $pdo): array
{
    $query = $pdo->prepare("SELECT id FROM users WHERE email=? AND role='customer' AND is_active=1");
    $ids = [];
    foreach (['maria@example.com', 'jose@example.com'] as $email) {
        $query->execute([$email]);
        $id = $query->fetchColumn();
        if (!$id) {
            throw new RuntimeException("The existing development customer {$email} is unavailable; no customer accounts will be created.");
        }
        $ids[] = (int)$id;
    }
    return $ids;
}

function dssSeedAdminId(PDO $pdo): int
{
    $id = $pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1 ORDER BY id LIMIT 1")->fetchColumn();
    if (!$id) {
        throw new RuntimeException('An active development administrator is required to populate synthetic review metadata.');
    }
    return (int)$id;
}

function dssSeedMarkerPreflight(PDO $pdo, array $account, bool $forReset = false): void
{
    $user = $account['user'];
    $profile = $account['profile'];
    if (!$user || !$profile) {
        if ($forReset && !$user) {
            return;
        }
        throw new RuntimeException('A reserved demo account or its marked worker profile is missing.');
    }
    $userId = (int)$user['id'];
    $profileId = (int)$profile['id'];
    $worker = $account['worker'];

    $expectedKeys = [];
    for ($job = 1; $job <= (int)$worker['jobs']; $job++) {
        $expectedKeys[dssSeedRequestKey($worker, $job)] = true;
    }
    $bookings = $pdo->prepare('SELECT id, customer_id, request_key, notes FROM bookings WHERE worker_id=?');
    $bookings->execute([$userId]);
    $bookingIds = [];
    foreach ($bookings->fetchAll() as $booking) {
        $isSeed = str_starts_with((string)$booking['notes'], DSS_SEED_MARKER)
            || (is_string($booking['request_key']) && isset($expectedKeys[$booking['request_key']]));
        if (!$isSeed) {
            throw new RuntimeException("{$worker['name']} has a non-seed booking; refusing to overwrite or remove it.");
        }
        $bookingIds[] = (int)$booking['id'];
    }

    $reviews = $pdo->prepare('SELECT booking_id, customer_id, comment FROM reviews WHERE worker_id=? OR customer_id=?');
    $reviews->execute([$userId, $userId]);
    $knownBookings = array_fill_keys($bookingIds, true);
    foreach ($reviews->fetchAll() as $review) {
        if (!isset($knownBookings[(int)$review['booking_id']])
            || !str_starts_with((string)$review['comment'], DSS_SEED_MARKER)) {
            throw new RuntimeException("{$worker['name']} has a non-seed review; refusing to overwrite or remove it.");
        }
    }

    $services = $pdo->prepare('SELECT service_id, evidence_summary FROM worker_specific_services WHERE worker_id=?');
    $services->execute([$profileId]);
    foreach ($services->fetchAll() as $service) {
        if (!str_starts_with((string)$service['evidence_summary'], DSS_SEED_MARKER)) {
            throw new RuntimeException("{$worker['name']} has a non-seed service application; refusing to overwrite or remove it.");
        }
    }
    $certs = $pdo->prepare('SELECT id, admin_notes FROM worker_certifications WHERE worker_id=?');
    $certs->execute([$profileId]);
    foreach ($certs->fetchAll() as $certificate) {
        if (!str_starts_with((string)$certificate['admin_notes'], DSS_SEED_MARKER)) {
            throw new RuntimeException("{$worker['name']} has a non-seed credential; refusing to overwrite or remove it.");
        }
    }

    // If seed bookings have acquired additional restrictive dependents, refuse
    // destructive reset and leave the whole demo account intact.
    if ($forReset && $bookingIds) {
        dssSeedCheckRestrictiveBookingReferences($pdo, $bookingIds);
    }
    if ($forReset) {
        dssSeedCheckNoExternalUserReferences($pdo, $userId, $bookingIds);
        $uploads = $pdo->prepare('SELECT COUNT(*) FROM portfolio_images WHERE worker_id=?');
        $uploads->execute([$profileId]);
        $workerServices = $pdo->prepare('SELECT category_id FROM worker_services WHERE worker_id=? ORDER BY category_id');
        $workerServices->execute([$profileId]);
        $actualCategories = array_map('intval', $workerServices->fetchAll(PDO::FETCH_COLUMN));
        $serviceCategories = $pdo->prepare('SELECT DISTINCT s.category_id FROM worker_specific_services ws
            JOIN service_catalog s ON s.id=ws.service_id
            WHERE ws.worker_id=? AND ws.evidence_summary LIKE ? ORDER BY s.category_id');
        $serviceCategories->execute([$profileId, DSS_SEED_MARKER . '%']);
        $expectedCategories = array_map('intval', $serviceCategories->fetchAll(PDO::FETCH_COLUMN));
        $userData = $pdo->prepare('SELECT avatar,name,address,default_barangay,phone FROM users WHERE id=?');
        $userData->execute([$userId]);
        $userRow = $userData->fetch();
        $profileData = $pdo->prepare('SELECT * FROM worker_profiles WHERE id=?');
        $profileData->execute([$profileId]);
        $profileRow = $profileData->fetch();
        $profileFields = [
            'id_document','resume_file_path','resume_completed_at','availability_note','certifications',
            'work_history_json','references_json','tools_declared_json','safety_pledge_agreed_at',
        ];
        $hasWorkerEnteredProfileData = false;
        foreach ($profileFields as $field) {
            $hasWorkerEnteredProfileData = $hasWorkerEnteredProfileData || !empty($profileRow[$field]);
        }
        $expectedAddress = 'Brgy. ' . $worker['barangay'] . ', Bacolod City, Negros Occidental, Philippines';
        if ((int)$uploads->fetchColumn() > 0 || $actualCategories !== $expectedCategories
            || !empty($userRow['avatar']) || !empty($userRow['phone'])
            || $userRow['name'] !== $worker['name'] || $userRow['address'] !== $expectedAddress
            || $userRow['default_barangay'] !== $worker['barangay']
            || (string)$profileRow['bio'] !== dssSeedBio($worker) || $hasWorkerEnteredProfileData) {
            throw new RuntimeException("{$worker['name']} has profile uploads or edits outside the seed; reset was stopped.");
        }
    }
}

function dssSeedCheckRestrictiveBookingReferences(PDO $pdo, array $bookingIds): void
{
    $query = $pdo->query("SELECT k.TABLE_NAME, k.COLUMN_NAME, r.DELETE_RULE
        FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.REFERENTIAL_CONSTRAINTS r
          ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME
         AND r.TABLE_NAME=k.TABLE_NAME
        WHERE k.CONSTRAINT_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME='bookings'");
    foreach ($query->fetchAll() as $reference) {
        // The seed preflight has already confirmed every review on these
        // workers belongs to a marked seed booking; reset deletes reviews first.
        if ($reference['TABLE_NAME'] === 'reviews') {
            continue;
        }
        if (in_array($reference['DELETE_RULE'], ['CASCADE', 'SET NULL'], true)) {
            continue;
        }
        $table = str_replace('`', '``', (string)$reference['TABLE_NAME']);
        $column = str_replace('`', '``', (string)$reference['COLUMN_NAME']);
        foreach ($bookingIds as $bookingId) {
            $check = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}`=?");
            $check->execute([$bookingId]);
            if ((int)$check->fetchColumn() > 0) {
                throw new RuntimeException("Seed booking {$bookingId} has linked {$reference['TABLE_NAME']} records; reset was stopped to preserve them.");
            }
        }
    }
}

function dssSeedCheckNoExternalUserReferences(PDO $pdo, int $userId, array $seedBookingIds): void
{
    $references = $pdo->query("SELECT k.TABLE_NAME,k.COLUMN_NAME
        FROM information_schema.KEY_COLUMN_USAGE k
        WHERE k.CONSTRAINT_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME='users'
          AND k.REFERENCED_COLUMN_NAME='id'");
    $managed = [
        'worker_profiles:user_id' => true,
        'bookings:worker_id' => true,
        'reviews:worker_id' => true,
        'reviews:customer_id' => true,
    ];
    foreach ($references->fetchAll() as $reference) {
        $tableName = (string)$reference['TABLE_NAME'];
        $columnName = (string)$reference['COLUMN_NAME'];
        if (isset($managed[$tableName . ':' . $columnName])) {
            continue;
        }
        $table = str_replace('`', '``', $tableName);
        $column = str_replace('`', '``', $columnName);
        if ($tableName === 'booking_status_history' && $columnName === 'changed_by' && $seedBookingIds) {
            $marks = implode(',', array_fill(0, count($seedBookingIds), '?'));
            $check = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}`=? AND booking_id NOT IN ({$marks})");
            $check->execute(array_merge([$userId], $seedBookingIds));
        } else {
            $check = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}`=?");
            $check->execute([$userId]);
        }
        if ((int)$check->fetchColumn() > 0) {
            throw new RuntimeException("This demo account has linked {$tableName} records outside the seed set; reset was stopped.");
        }
    }
}

function dssSeedUpsertUserAndProfile(PDO $pdo, array $worker, ?array $existing): array
{
    $email = dssSeedEmail($worker);
    $address = 'Brgy. ' . $worker['barangay'] . ', Bacolod City, Negros Occidental, Philippines';
    $bio = dssSeedBio($worker);
    if ($existing === null || $existing['user'] === null) {
        $insert = $pdo->prepare("INSERT INTO users
            (name,email,password,role,phone,address,default_barangay,default_lat,default_lng,is_active,is_verified,email_verified_at)
            VALUES (?,?,?,'worker',NULL,?,?,NULL,NULL,1,1,NOW())");
        $insert->execute([$worker['name'], $email, DSS_SEED_PASSWORD_HASH, $address, $worker['barangay']]);
        $userId = (int)$pdo->lastInsertId();
        $profileId = null;
    } else {
        $userId = (int)$existing['user']['id'];
        $update = $pdo->prepare("UPDATE users SET name=?,password=?,phone=NULL,address=?,default_barangay=?,
            default_lat=NULL,default_lng=NULL,is_active=1,is_verified=1,email_verified_at=COALESCE(email_verified_at,NOW())
            WHERE id=? AND role='worker'");
        $update->execute([$worker['name'], DSS_SEED_PASSWORD_HASH, $address, $worker['barangay'], $userId]);
        $profileId = (int)$existing['profile']['id'];
    }

    if ($profileId === null) {
        $insert = $pdo->prepare('INSERT INTO worker_profiles
            (user_id,bio,hourly_rate,experience_years,service_radius_km,is_available,lat,lng,avg_rating,total_jobs,total_earnings,accepts_advance_booking,service_lat,service_lng)
            VALUES (?,?,0,?,25,?,NULL,NULL,0,0,0,1,?,?)');
        $insert->execute([$userId, $bio, $worker['experience'], $worker['online'] ? 1 : 0, $worker['lat'], $worker['lng']]);
        $profileId = (int)$pdo->lastInsertId();
    } else {
        $update = $pdo->prepare('UPDATE worker_profiles SET bio=?,experience_years=?,service_radius_km=25,
            is_available=?,lat=NULL,lng=NULL,accepts_advance_booking=1,service_lat=?,service_lng=? WHERE id=? AND user_id=?');
        $update->execute([$bio, $worker['experience'], $worker['online'] ? 1 : 0, $worker['lat'], $worker['lng'], $profileId, $userId]);
    }
    return ['user_id' => $userId, 'profile_id' => $profileId, 'email' => $email];
}

function dssSeedCredential(PDO $pdo, array $worker, array $service, int $profileId, int $adminId): int
{
    $marker = dssSeedMarkerText('synthetic eligibility fixture only; not a genuine certificate or government record.');
    $find = $pdo->prepare('SELECT * FROM worker_certifications WHERE worker_id=? AND category_id=? AND admin_notes=? ORDER BY id LIMIT 1');
    $find->execute([$profileId, (int)$service['category_id'], $marker]);
    $existing = $find->fetch();
    $technical = $service['qualification_class'] === 'technical_competency';
    $type = $technical ? 'tesda_nc2' : 'other_unclassified';
    $title = $technical
        ? 'DEMO ONLY ' . $service['category_name'] . ' TESDA NC II competency record (synthetic)'
        : 'DEMO ONLY ' . $service['category_name'] . ' practical experience record (synthetic)';
    $issuer = $technical
        ? 'TESDA label used only to satisfy the demo rule; not a TESDA credential'
        : 'FixItPro demo fixture; not a credential issuer';
    $issued = date('Y-m-d', strtotime('-30 days'));
    $expiry = '2099-12-31';
    $scope = (string)$service['category_name'] . ' only; synthetic demonstration data';
    $file = 'DEMO_DSS_BACOLOD_SYNTHETIC_NO_DOCUMENT';

    if ($existing) {
        $update = $pdo->prepare('UPDATE worker_certifications SET credential_type=?,regulatory_scope=?,cert_name=?,issuing_body=?,
            certificate_number=?,issued_date=?,expiry_date=?,requires_expiry_date=1,file_path=?,status=\'approved\',
            reviewed_by=?,reviewed_at=NOW(),admin_notes=? WHERE id=?');
        $update->execute([$type, $scope, $title, $issuer, 'DEMO-' . strtoupper(substr($worker['slug'], 0, 18)),
            $issued, $expiry, $file, $adminId, $marker, (int)$existing['id']]);
        return (int)$existing['id'];
    }
    $insert = $pdo->prepare('INSERT INTO worker_certifications
        (worker_id,category_id,credential_type,regulatory_scope,cert_name,issuing_body,certificate_number,issued_date,expiry_date,
         requires_expiry_date,file_path,status,admin_notes,reviewed_by,reviewed_at)
        VALUES (?,?,?,?,?,?,?,?,?,1,?,\'approved\',?,?,NOW())');
    $insert->execute([$profileId, (int)$service['category_id'], $type, $scope, $title, $issuer,
        'DEMO-' . strtoupper(substr($worker['slug'], 0, 18)), $issued, $expiry, $file, $marker, $adminId]);
    return (int)$pdo->lastInsertId();
}

function dssSeedServiceApplication(PDO $pdo, array $worker, array $service, int $profileId, int $adminId, int $certificateId): float
{
    $marker = dssSeedMarkerText('synthetic eligibility fixture only; not a real worker qualification.');
    $query = $pdo->prepare('SELECT evidence_summary FROM worker_specific_services WHERE worker_id=? AND service_id=?');
    $query->execute([$profileId, (int)$service['id']]);
    $existing = $query->fetchColumn();
    if ($existing !== false && !str_starts_with((string)$existing, DSS_SEED_MARKER)) {
        throw new RuntimeException("{$worker['name']} already has a non-seed application for {$service['name']}.");
    }
    $price = dssSeedPrice($service, $worker['tier']);
    $application = $pdo->prepare("INSERT INTO worker_specific_services
        (worker_id,service_id,starting_price,starting_price_unit,approval_status,evidence_summary,review_notes,reviewed_by,reviewed_at,is_active)
        VALUES (?,?,?,?,'approved',?,?,?,NOW(),1)
        ON DUPLICATE KEY UPDATE starting_price=VALUES(starting_price),starting_price_unit=VALUES(starting_price_unit),
        approval_status='approved',evidence_summary=VALUES(evidence_summary),review_notes=VALUES(review_notes),
        reviewed_by=VALUES(reviewed_by),reviewed_at=NOW(),approval_valid_until=NULL,is_active=1");
    $application->execute([$profileId, (int)$service['id'], number_format($price, 2, '.', ''),
        (string)$service['reference_price_unit'], $marker, 'Approved synthetic demo evidence; not a real qualification.', $adminId]);

    $certificate = $pdo->prepare('SELECT * FROM worker_certifications WHERE id=? AND worker_id=?');
    $certificate->execute([$certificateId, $profileId]);
    $credential = $certificate->fetch();
    if (!$credential) {
        throw new RuntimeException('Synthetic demo credential was not persisted.');
    }
    $evidenceRole = $service['qualification_class'] === 'technical_competency'
        ? 'technical_competency'
        : 'practical_experience';
    $credentialFingerprint = WorkerSpecificServiceManagement::fingerprint($credential);
    $evidence = $pdo->prepare("INSERT INTO worker_specific_service_credentials
        (worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes,credential_fingerprint)
        VALUES (?,?,?,?,'verified',?,NOW(),?,?)
        ON DUPLICATE KEY UPDATE evidence_role=VALUES(evidence_role),review_status='verified',reviewed_by=VALUES(reviewed_by),
        reviewed_at=NOW(),review_notes=VALUES(review_notes),credential_fingerprint=VALUES(credential_fingerprint)");
    $evidence->execute([$profileId, (int)$service['id'], $certificateId, $evidenceRole, $adminId,
        dssSeedMarkerText('synthetic relevance review only; no real credential was submitted.'), $credentialFingerprint]);
    return $price;
}

function dssSeedUpsertBookingsAndReviews(PDO $pdo, array $worker, int $userId, array $services, array $customerIds): float
{
    $serviceList = array_values(array_map(static fn(string $key): array => $services[$key], $worker['services']));
    $ratingValues = dssSeedReviewRatings((float)$worker['rating'], (int)$worker['reviews']);
    $earnings = 0.0;
    $insertBooking = $pdo->prepare("INSERT INTO bookings
        (customer_id,worker_id,category_id,title,scheduled_at,address,lat,lng,status,started_at,completed_at,
         total_price,duration_hours,estimated_duration_hours,estimated_labor_cost,pricing_method,booking_model,
         service_barangay,notes,request_key,request_fingerprint)
        VALUES (?,?,?,?,?,?,?,?,'completed',?,?,?,?,1,?,'fixed','legacy_hourly',?,?,?,?)
        ON DUPLICATE KEY UPDATE worker_id=VALUES(worker_id),category_id=VALUES(category_id),title=VALUES(title),
        scheduled_at=VALUES(scheduled_at),address=VALUES(address),lat=VALUES(lat),lng=VALUES(lng),status='completed',
        started_at=VALUES(started_at),completed_at=VALUES(completed_at),total_price=VALUES(total_price),duration_hours=VALUES(duration_hours),
        estimated_duration_hours=1,estimated_labor_cost=VALUES(estimated_labor_cost),pricing_method='fixed',booking_model='legacy_hourly',
        service_barangay=VALUES(service_barangay),notes=VALUES(notes),request_fingerprint=VALUES(request_fingerprint)");
    $findBooking = $pdo->prepare('SELECT id,worker_id,notes FROM bookings WHERE customer_id=? AND request_key=? LIMIT 1');
    $findReview = $pdo->prepare("SELECT comment FROM reviews WHERE booking_id=? AND reviewer_role='customer' LIMIT 1");
    $insertReview = $pdo->prepare("INSERT INTO reviews
        (booking_id,customer_id,worker_id,reviewer_role,rating,comment,created_at,punctuality_rating,quality_rating,
         communication_rating,is_hidden,is_published,review_deadline_at,published_at)
        VALUES (?,?,?,'customer',?,?,?,?,?,?,0,1,?,?)
        ON DUPLICATE KEY UPDATE customer_id=VALUES(customer_id),worker_id=VALUES(worker_id),rating=VALUES(rating),
        comment=VALUES(comment),created_at=VALUES(created_at),punctuality_rating=VALUES(punctuality_rating),
        quality_rating=VALUES(quality_rating),communication_rating=VALUES(communication_rating),is_hidden=0,
        is_published=1,review_deadline_at=VALUES(review_deadline_at),published_at=VALUES(published_at)");

    $today = new DateTimeImmutable('today 10:00:00', new DateTimeZone('Asia/Manila'));
    for ($job = 1; $job <= (int)$worker['jobs']; $job++) {
        $customerId = $customerIds[($job + (int)$worker['jobs']) % count($customerIds)];
        $service = $serviceList[($job - 1) % count($serviceList)];
        $rate = dssSeedPrice($service, $worker['tier']);
        $daysBack = 10 + ($job * 2) + (array_search($worker, dssSeedWorkers(), true) % 3) * 4;
        $scheduled = $today->modify('-' . $daysBack . ' days')->setTime(9 + (($job % 7) * 2), 0);
        $started = $scheduled->modify('+15 minutes');
        $completed = $started->modify('+90 minutes');
        $address = 'Brgy. ' . $worker['barangay'] . ', Bacolod City, Negros Occidental';
        $notes = dssSeedMarkerText('synthetic completed service ' . $job . ' of ' . $worker['jobs'] . '; no real work occurred.');
        $requestKey = dssSeedRequestKey($worker, $job);
        $findBooking->execute([$customerId, $requestKey]);
        $oldBooking = $findBooking->fetch();
        if ($oldBooking && ((int)$oldBooking['worker_id'] !== $userId
            || !str_starts_with((string)$oldBooking['notes'], DSS_SEED_MARKER))) {
            throw new RuntimeException("Generated request key for {$worker['name']} conflicts with an unmarked booking.");
        }
        $requestFingerprint = hash('sha256', DSS_SEED_MARKER . $requestKey . ':' . (int)$service['id']);
        $insertBooking->execute([
            $customerId, $userId, (int)$service['category_id'], $service['name'], $scheduled->format('Y-m-d H:i:s'),
            $address, (float)$worker['lat'], (float)$worker['lng'], $started->format('Y-m-d H:i:s'),
            $completed->format('Y-m-d H:i:s'), number_format($rate, 2, '.', ''), 1.5,
            number_format($rate, 2, '.', ''), $worker['barangay'], $notes, $requestKey, $requestFingerprint,
        ]);
        $findBooking->execute([$customerId, $requestKey]);
        $booking = $findBooking->fetch();
        if (!$booking || (int)$booking['worker_id'] !== $userId
            || !str_starts_with((string)$booking['notes'], DSS_SEED_MARKER)) {
            throw new RuntimeException('A generated completed booking failed its ownership check.');
        }
        $bookingId = (int)$booking['id'];
        $earnings += $rate;

        if ($job <= (int)$worker['reviews']) {
            $findReview->execute([$bookingId]);
            $existingComment = $findReview->fetchColumn();
            if ($existingComment !== false && !str_starts_with((string)$existingComment, DSS_SEED_MARKER)) {
                throw new RuntimeException("Booking {$bookingId} already has a non-seed customer review.");
            }
            $stars = $ratingValues[$job - 1];
            $reviewDate = $completed->modify('+2 hours')->format('Y-m-d H:i:s');
            $deadline = $completed->modify('+7 days')->format('Y-m-d H:i:s');
            $comment = dssSeedMarkerText('synthetic sample review; not a real customer statement.');
            $insertReview->execute([$bookingId, $customerId, $userId, $stars, $comment, $reviewDate,
                $stars, $stars, $stars, $deadline, $reviewDate]);
        }
    }
    return $earnings;
}

function dssSeedRun(PDO $pdo): void
{
    $services = dssSeedLoadServices($pdo);
    $customers = dssSeedEnsureCustomers($pdo);
    $adminId = dssSeedAdminId($pdo);
    $accounts = dssSeedGetAccounts($pdo);
    foreach ($accounts as $account) {
        if ($account['user'] !== null) {
            dssSeedMarkerPreflight($pdo, $account);
        }
    }

    $pdo->beginTransaction();
    try {
        $upsertCategory = $pdo->prepare('INSERT INTO worker_services (worker_id,category_id) VALUES (?,?)
            ON DUPLICATE KEY UPDATE category_id=VALUES(category_id)');
        $upsertSchedule = $pdo->prepare('INSERT INTO worker_schedule (worker_id,weekday,is_working,start_time,end_time)
            VALUES (?, ?, 1, \'08:00:00\', \'22:00:00\')
            ON DUPLICATE KEY UPDATE is_working=1,start_time=VALUES(start_time),end_time=VALUES(end_time)');
        $clearUnavailable = $pdo->prepare('DELETE FROM worker_unavailable_dates WHERE worker_id=?');
        $clearExceptions = $pdo->prepare('DELETE FROM worker_schedule_exceptions WHERE worker_id=?');

        foreach (dssSeedWorkers() as $worker) {
            if (!isWithinBacolodBoundary((float)$worker['lat'], (float)$worker['lng'])) {
                throw new RuntimeException("The configured service pin for {$worker['name']} is outside the Bacolod boundary.");
            }
            $email = dssSeedEmail($worker);
            $saved = dssSeedUpsertUserAndProfile($pdo, $worker, $accounts[$email]);
            $profileId = $saved['profile_id'];
            $clearUnavailable->execute([$profileId]);
            $clearExceptions->execute([$profileId]);
            for ($weekday = 0; $weekday <= 6; $weekday++) {
                $upsertSchedule->execute([$profileId, $weekday]);
            }

            $workerServiceRows = [];
            foreach ($worker['services'] as $serviceKey) {
                $service = $services[$serviceKey];
                $certificateId = dssSeedCredential($pdo, $worker, $service, $profileId, $adminId);
                $price = dssSeedServiceApplication($pdo, $worker, $service, $profileId, $adminId, $certificateId);
                $workerServiceRows[(int)$service['category_id']] = true;
            }
            foreach (array_keys($workerServiceRows) as $categoryId) {
                $upsertCategory->execute([$profileId, $categoryId]);
            }

            // Job history cycles through the worker's assigned services; its
            // per-job amount uses that live catalog range, not a hardcoded rate.
            $actualEarnings = dssSeedUpsertBookingsAndReviews($pdo, $worker, $saved['user_id'], $services, $customers);
            $refresh = $pdo->prepare('UPDATE worker_profiles SET avg_rating=?,total_jobs=?,total_earnings=? WHERE id=?');
            $computedAverage = array_sum(dssSeedReviewRatings((float)$worker['rating'], (int)$worker['reviews'])) / (int)$worker['reviews'];
            $refresh->execute([number_format($computedAverage, 2, '.', ''), (int)$worker['jobs'], number_format($actualEarnings, 2, '.', ''), $profileId]);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    fwrite(STDOUT, "Seeded or re-synced 10 synthetic Bacolod DSS workers, 354 completed jobs, and 299 one-to-one customer reviews.\n");
}

function dssSeedReset(PDO $pdo): void
{
    $accounts = dssSeedGetAccounts($pdo);
    foreach ($accounts as $account) {
        dssSeedMarkerPreflight($pdo, $account, true);
    }

    $pdo->beginTransaction();
    try {
        foreach ($accounts as $account) {
            if (!$account['user']) {
                continue;
            }
            $worker = $account['worker'];
            $userId = (int)$account['user']['id'];
            $profileId = (int)$account['profile']['id'];
            $keys = [];
            for ($job = 1; $job <= (int)$worker['jobs']; $job++) {
                $keys[] = dssSeedRequestKey($worker, $job);
            }
            $bookingQuery = $pdo->prepare('SELECT id FROM bookings WHERE worker_id=? AND notes LIKE ?');
            $bookingQuery->execute([$userId, DSS_SEED_MARKER . '%']);
            $bookingIds = array_map('intval', $bookingQuery->fetchAll(PDO::FETCH_COLUMN));
            if ($keys) {
                $keyMarks = implode(',', array_fill(0, count($keys), '?'));
                $keyQuery = $pdo->prepare("SELECT id FROM bookings WHERE worker_id=? AND request_key IN ($keyMarks)");
                $keyQuery->execute(array_merge([$userId], $keys));
                $bookingIds = array_values(array_unique(array_merge($bookingIds, array_map('intval', $keyQuery->fetchAll(PDO::FETCH_COLUMN)))));
            }
            if ($bookingIds) {
                $marks = implode(',', array_fill(0, count($bookingIds), '?'));
                $pdo->prepare("DELETE FROM reviews WHERE booking_id IN ($marks)")->execute($bookingIds);
                $pdo->prepare("DELETE FROM bookings WHERE id IN ($marks)")->execute($bookingIds);
            }
            $pdo->prepare('DELETE e FROM worker_specific_service_credentials e
                JOIN worker_specific_services ws ON ws.worker_id=e.worker_id AND ws.service_id=e.service_id
                WHERE ws.worker_id=? AND ws.evidence_summary LIKE ?')->execute([$profileId, DSS_SEED_MARKER . '%']);
            $pdo->prepare('DELETE FROM worker_specific_services WHERE worker_id=? AND evidence_summary LIKE ?')
                ->execute([$profileId, DSS_SEED_MARKER . '%']);
            $pdo->prepare('DELETE FROM worker_certifications WHERE worker_id=? AND admin_notes LIKE ?')
                ->execute([$profileId, DSS_SEED_MARKER . '%']);
            $pdo->prepare('DELETE FROM users WHERE id=? AND role=\'worker\'')->execute([$userId]);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    fwrite(STDOUT, "Removed only marked Bacolod DSS demo workers and their synthetic seed records.\n");
}

function dssSeedVerify(PDO $pdo, bool $printBreakdown = true): array
{
    $services = dssSeedLoadServices($pdo);
    $accounts = dssSeedGetAccounts($pdo);
    $points = [
        'Villamonte' => [10.6720, 122.9700],
        'Mandalagan' => [10.6980, 122.9650],
        'Singcang-Airport' => [10.6410, 122.9420],
    ];
    foreach ($points as $name => [$lat, $lng]) {
        if (!isWithinBacolodBoundary($lat, $lng)) {
            throw new RuntimeException("DSS verification origin {$name} is outside the Bacolod boundary.");
        }
    }
    $expectedIdsByService = [];
    $seededAccountsById = [];
    foreach ($accounts as $email => $account) {
        if (!$account['user'] || !$account['profile']) {
            throw new RuntimeException("The seed account {$email} is missing; run the seeder first.");
        }
        $seededAccountsById[(int)$account['user']['id']] = $account;
        $worker = $account['worker'];
        if (!isWithinBacolodBoundary((float)$account['profile']['service_lat'], (float)$account['profile']['service_lng'])) {
            throw new RuntimeException("{$worker['name']} has a service pin outside Bacolod City.");
        }
        if ((int)$account['user']['is_active'] !== 1) {
            throw new RuntimeException("{$worker['name']} is not active.");
        }
        $verified = $pdo->prepare('SELECT is_verified,email_verified_at FROM users WHERE id=?');
        $verified->execute([(int)$account['user']['id']]);
        $verification = $verified->fetch();
        if (!$verification || (int)$verification['is_verified'] !== 1 || !$verification['email_verified_at']) {
            throw new RuntimeException("{$worker['name']} lacks the verified-account/email flags required by discovery.");
        }
        $schedule = $pdo->prepare('SELECT COUNT(*) AS days, SUM(is_working=1 AND start_time=\'08:00:00\' AND end_time=\'22:00:00\') AS full_days FROM worker_schedule WHERE worker_id=?');
        $schedule->execute([(int)$account['profile']['id']]);
        $hours = $schedule->fetch();
        $unavailable = $pdo->prepare('SELECT (SELECT COUNT(*) FROM worker_unavailable_dates WHERE worker_id=?) + (SELECT COUNT(*) FROM worker_schedule_exceptions WHERE worker_id=?)');
        $unavailable->execute([(int)$account['profile']['id'], (int)$account['profile']['id']]);
        if ((int)$hours['days'] !== 7 || (int)$hours['full_days'] !== 7 || (int)$unavailable->fetchColumn() !== 0) {
            throw new RuntimeException("{$worker['name']} does not have the required 7-day 08:00–22:00 availability without blackouts.");
        }
        $aggregate = $pdo->prepare("SELECT COUNT(*) AS review_count,SUM(rating) AS star_sum,AVG(rating) AS average FROM reviews
            WHERE worker_id=? AND is_hidden=0 AND is_published=1 AND reviewer_role='customer'");
        $aggregate->execute([(int)$account['user']['id']]);
        $ratings = $aggregate->fetch();
        if ((int)$ratings['review_count'] !== (int)$worker['reviews']) {
            throw new RuntimeException("{$worker['name']} has an unexpected live DSS review count.");
        }
        $expectedStarSum = (int)round((float)$worker['rating'] * (int)$worker['reviews'], 0, PHP_ROUND_HALF_UP);
        if ((int)$ratings['star_sum'] !== $expectedStarSum) {
            $roundedTarget = $expectedStarSum / (int)$worker['reviews'];
            throw new RuntimeException(sprintf(
                '%s live review star total %d differs from nearest achievable total %d (average %.4f, count %d).',
                $worker['name'], (int)$ratings['star_sum'], $expectedStarSum, $roundedTarget, (int)$ratings['review_count']
            ));
        }
        $completed = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE worker_id=? AND status='completed'");
        $completed->execute([(int)$account['user']['id']]);
        if ((int)$completed->fetchColumn() !== (int)$worker['jobs']) {
            throw new RuntimeException("{$worker['name']} has an unexpected completed-job count.");
        }
        foreach ($worker['services'] as $serviceKey) {
            $service = $services[$serviceKey];
            $price = $pdo->prepare('SELECT ws.starting_price,ws.starting_price_unit,sc.reference_price_lower,sc.reference_price_upper,sc.reference_price_unit,sc.reference_status
                FROM worker_specific_services ws JOIN service_catalog sc ON sc.id=ws.service_id
                WHERE ws.worker_id=? AND ws.service_id=? AND ws.approval_status=\'approved\' AND ws.is_active=1');
            $price->execute([(int)$account['profile']['id'], (int)$service['id']]);
            $row = $price->fetch();
            if (!$row || $row['reference_status'] !== 'validated'
                || (float)$row['starting_price'] <= (float)$row['reference_price_lower']
                || (float)$row['starting_price'] >= (float)$row['reference_price_upper']
                || $row['starting_price_unit'] !== $row['reference_price_unit']) {
                throw new RuntimeException("{$worker['name']} has a service price outside its strictly validated catalog range.");
            }
            $expectedIdsByService[$serviceKey][] = (int)$account['user']['id'];
        }
    }

    $ratingFilter = SpecificQuoteReviewService::publishedWorkerReviewSql($pdo);
    $busyQuery = $pdo->prepare("SELECT EXISTS(SELECT 1 FROM bookings WHERE worker_id=? AND status IN ('arrived','in_progress'))");
    $rankRows = 0;
    $seenWorkers = [];
    $locationOrders = [];
    foreach ($services as $serviceKey => $service) {
        foreach ($points as $pointName => [$lat, $lng]) {
            $result = SpecificServiceDiscovery::search($pdo, [
                'services' => (string)$service['id'], 'date' => '', 'slot' => '', 'sort' => 'recommended',
                'scheduling_mode' => 'specific',
            ], $lat, $lng);
            $workers = $result['workers'] ?? [];
            $expectedIds = $expectedIdsByService[$serviceKey] ?? [];
            $actualIds = array_map(static fn(array $w): int => (int)$w['id'], $workers);
            $actualSet = array_fill_keys($actualIds, true);
            foreach ($expectedIds as $expectedId) {
                if (!isset($actualSet[$expectedId])) {
                    throw new RuntimeException("The real discovery pipeline omitted a seeded worker for {$service['category_name']} near {$pointName}.");
                }
            }
            $lastScore = INF;
            $order = [];
            foreach ($workers as $index => $discovered) {
                $userId = (int)$discovered['id'];
                $account = $seededAccountsById[$userId] ?? null;
                $busyQuery->execute([$userId]);
                $busy = (bool)$busyQuery->fetchColumn();
                $average = $discovered['avg_rating'] === null ? 0.0 : (float)$discovered['avg_rating'];
                $score = WorkerRecommendationRanker::score(
                    $average,
                    (int)$discovered['review_count'],
                    (float)$discovered['distance_km'],
                    (bool)$discovered['is_available'],
                    $busy,
                    DSS_WEIGHT_RATING,
                    DSS_WEIGHT_PROXIMITY,
                    DSS_WEIGHT_AVAILABILITY,
                    DSS_BAYESIAN_M,
                    DSS_BAYESIAN_PRIOR,
                    25.0,
                    false
                );
                if (abs((float)$discovered['score'] - (float)$score['final_score']) > 0.00000001
                    || (float)$discovered['score'] > $lastScore + 0.00000001) {
                    throw new RuntimeException('The live discovery score/rank does not match WorkerRecommendationRanker::score().');
                }
                $lastScore = (float)$discovered['score'];
                if ($account === null) {
                    continue;
                }
                $seenWorkers[$userId] = true;
                $order[] = $userId;
                $rankRows++;
                if ($printBreakdown) {
                    $ratingPoints = $score['rating_score'] * DSS_WEIGHT_RATING * 100;
                    $distancePoints = $score['proximity_score'] * DSS_WEIGHT_PROXIMITY * 100;
                    $availabilityPoints = $score['availability_score'] * DSS_WEIGHT_AVAILABILITY * 100;
                    $final = $score['final_score'] * 100;
                    fwrite(STDOUT, sprintf(
                        "%s @ %s | #%d %-18s | rating %.2f/%d: %.1f/40 | distance %.2f km: %.1f/40 | availability %.1f/20 | DSS %.2f/100\n",
                        $service['category_name'], $pointName, $index + 1, $discovered['name'],
                        $average, (int)$discovered['review_count'], $ratingPoints,
                        (float)$discovered['distance_km'], $distancePoints,
                        $availabilityPoints, $final
                    ));
                }
            }
            $locationOrders[$serviceKey][$pointName] = $order;
        }
    }

    $expectedAccountCount = count(dssSeedWorkers());
    if (count($seenWorkers) !== $expectedAccountCount) {
        throw new RuntimeException('One or more of the 10 seeded workers never appeared in live DSS discovery.');
    }
    $dynamicRanks = false;
    foreach ($locationOrders as $orders) {
        if (count(array_unique(array_map('json_encode', array_values($orders)))) > 1) {
            $dynamicRanks = true;
            break;
        }
    }
    if (!$dynamicRanks) {
        throw new RuntimeException('Live DSS order did not change across the three Bacolod locations.');
    }

    $oneToOne = $pdo->query("SELECT COUNT(*) FROM reviews r JOIN bookings b ON b.id=r.booking_id
        WHERE r.comment LIKE 'DEMO_DSS_BACOLOD:%' AND b.notes LIKE 'DEMO_DSS_BACOLOD:%'
          AND r.reviewer_role='customer' AND b.status='completed'")->fetchColumn();
    $seedReviews = $pdo->query("SELECT COUNT(*) FROM reviews WHERE comment LIKE 'DEMO_DSS_BACOLOD:%'")->fetchColumn();
    if ((int)$oneToOne !== 299 || (int)$seedReviews !== 299) {
        throw new RuntimeException('Synthetic review rows are not linked one-to-one to seeded completed bookings.');
    }
    $priceCount = $pdo->query("SELECT COUNT(*) FROM worker_specific_services ws
        JOIN service_catalog s ON s.id=ws.service_id JOIN worker_profiles wp ON wp.id=ws.worker_id
        WHERE ws.evidence_summary LIKE 'DEMO_DSS_BACOLOD:%' AND ws.approval_status='approved' AND ws.is_active=1
          AND s.reference_status='validated' AND ws.starting_price>s.reference_price_lower
          AND ws.starting_price<s.reference_price_upper AND ws.starting_price_unit=s.reference_price_unit")->fetchColumn();
    if ((int)$priceCount !== 30) {
        throw new RuntimeException('One or more of the 30 synthetic service prices failed the live catalog range check.');
    }

    fwrite(STDOUT, sprintf(
        "PASS: real SpecificServiceDiscovery + WorkerRecommendationRanker verified %d ranked rows across 8 services and 3 Bacolod locations; all 10 workers appeared.\n",
        $rankRows
    ));
    fwrite(STDOUT, "PASS: 7-day schedules, map pins, verified account flags, closest achievable ratings, completed jobs, and all 30 live catalog prices.\n");
    return ['rank_rows' => $rankRows, 'seed_reviews' => (int)$seedReviews, 'price_rows' => (int)$priceCount];
}

function dssSeedMain(array $argv): int
{
    $mode = $argv[1] ?? 'seed';
    if (count($argv) > 2 || !in_array($mode, ['seed', '--reset', '--verify'], true)) {
        fwrite(STDERR, "Usage: php database/seeds/seed_bacolod_dss_workers.php [--reset|--verify]\n");
        return 2;
    }
    $pdo = getDB();
    dssSeedCheckDatabase($pdo);
    dssSeedRequireSchema($pdo);

    require_once __DIR__ . '/../../includes/classes/WorkerSpecificServiceManagement.php';
    require_once __DIR__ . '/../../includes/classes/SpecificQuoteReviewService.php';
    require_once __DIR__ . '/../../includes/classes/SpecificServiceDiscovery.php';
    require_once __DIR__ . '/../../includes/classes/WorkerRecommendationRanker.php';

    if ($mode === '--reset') {
        dssSeedReset($pdo);
        return 0;
    }
    if ($mode === 'seed') {
        dssSeedRun($pdo);
    }
    dssSeedVerify($pdo, true);
    return 0;
}

try {
    exit(dssSeedMain($argv));
} catch (Throwable $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
