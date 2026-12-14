<?php

// Database-free: load only the pure path policy, never application configuration.
require_once dirname(__DIR__) . '/tools/release_filter.php';

$allowed = [
    'index.php', 'login.php', 'register.php', 'google_login.php',
    'forgot-password.php', 'reset-password.php', 'create_first_admin.php',
    'api/job_action.php', 'api/serve_document.php', 'cron/expire_bookings.php',
    'worker/dashboard.php', 'customer/book.php', 'admin/dashboard.php',
    'includes/auth.php', 'includes/auth_workflows.php', 'includes/config.php',
    'includes/config.local.example.php', 'includes/classes/BookingService.php',
    'includes/classes/AppointmentValidator.php',
    'assets/css/main.css', 'assets/js/booking.js', 'assets/js/service_area.js',
    'assets/data/bacolod-boundary.geojson', 'assets/sounds/notification.mp3',
    'assets/images/worker.png', 'assets/fonts/example.woff2',
    'assets/vendor/fonts/WixMadeforDisplay.ttf',
    'assets/vendor/fonts/InstrumentSans.ttf',
    'assets/vendor/fonts/SourceCodePro.ttf',
    'assets/vendor/fonts/wixmadefordisplay-OFL.txt',
    'assets/js/localization.js', 'assets/data/output.json',
    'vendor/autoload.php', 'vendor/composer/autoload_real.php',
    'vendor/composer/platform_check.php', 'vendor/composer/installed.json',
    'vendor/phpmailer/phpmailer/src/PHPMailer.php',
    'vendor/phpmailer/phpmailer/src/SMTP.php',
    'vendor/phpmailer/phpmailer/src/Exception.php',
    'vendor/phpmailer/phpmailer/language/phpmailer.lang-en.php',
    'vendor/phpmailer/phpmailer/LICENSE', 'composer.json', 'composer.lock',
    'db/install.sql', 'db/.htaccess', '.htaccess', 'includes/.htaccess',
    'storage/.htaccess', 'storage/index.php',
    'assets/uploads/.htaccess', 'assets/uploads/verifications/.htaccess',
    'assets/uploads/FixitProLogo-removebg-preview.png',
    'README.md', 'assets/images/Bacolod City.svg', 'assets/images/équipe.svg',
];
$disallowed = [
    '.env', '.env.local', '.env.production', '.env.example',
    'includes/.env', 'config/.env.local', 'nested/app/.env.staging',
    'includes/config.local.php', 'nested/config.local.php',
    'config/config.local.json', 'config/settings.local.yaml',
    'config/local.config.php', 'settings.env', 'env.local',
    'credentials.json', 'config/credentials.ini', 'secrets.yaml',
    'client_secret_oauth.json', 'service-account.json', 'auth.json',
    'google-client_secret.json', 'oauth-credentials.json',
    'config.production.php', 'config.dev.json',
    '.agents/skills/impeccable/bin/tool.exe', '.codex/hooks.json',
    '.impeccable/config.local.json', '.playwright-cli/snapshot.yml',
    'nested/.agents/secret.txt', 'nested/.codex/hooks.json',
    'nested/.impeccable/state.json', 'nested/.playwright-cli/a.png',
    '.git/config', '.vscode/settings.json', '.idea/workspace.xml',
    '.cache/data.json', '.npmrc', '.user.ini', '.DS_Store',
    'output/playwright/phase6/survey.json', 'output/evidence/a.png',
    'nested/output/a.json', 'test-results/result.json',
    'playwright-report/index.html', 'blob-report/report.zip',
    'assets/screenshots/home.png', 'evidence/account.json',
    'reports/private.csv', 'home-screenshot.png', 'playwright.config.js',
    'example.test.js', 'example.spec.php', 'coverage/index.html',
    'dist/release.zip', 'nested/dist/a.php', 'fixitpro-release-20261102.manifest.txt',
    'release.zip', 'release.7z', 'backup.tar.gz', 'dump.sql', 'dump.sql.gz',
    'db/demo_seed.sql', 'db/migration_phase2_pricing.sql', 'db/snapshot.json',
    'database/seeds/seed_bacolod_dss_workers.php',
    'database_schema_and_erd.txt', 'backups/before.php', 'backup/data.json',
    'database.dump', 'local.sqlite3', 'local.db', 'test_env.php',
    'storage/mail.json', 'storage/private/customer.pdf',
    'nested/storage/index.php', 'private/document.pdf', 'sessions/sess_123',
    'sess_example', 'logs/mail.json', 'error_log', 'error_log.1',
    'nested/log/runtime.txt', 'secret.pem', 'certificate.key', 'identity.pfx',
    'assets/uploads/verifications/identity.pdf',
    'assets/uploads/certifications/cert.png', 'assets/uploads/portfolio/photo.jpg',
    'assets/uploads/jobs/photo.jpg', 'assets/uploads/complaints/a.png',
    'assets/uploads/proofs/proof.pdf', 'assets/uploads/avatar.png',
    'assets/uploads/sub/FixitProLogo-removebg-preview.png',
    'nested/uploads/document.pdf', 'uploads/private.pdf',
    'tests/fixture.php', 'nested/fixtures/customer.json', 'tools/make_release.php',
    'docs/audit.md', 'PRODUCT.md', 'vendor/package/README.md',
    'scratch/a.php', 'tmp/a.php', 'temp/a.json', 'cache/a.json',
    'Stitch_Design_References/fixitpro_customer_home/code.html',
    'node_modules/module/index.js', '__pycache__/module.pyc',
    'file.php.bak', 'file.php.backup', 'file.php.bak.1', 'file.php.backup-20261102',
    'export.sql.txt', 'runtime.log.1', 'dump.sql.20261102',
    'file.php.old', 'file.php.orig', 'file.php~', 'file.swp', 'file.tmp',
    '', '/index.php', '\\index.php', 'C:\\project\\index.php', 'C:index.php',
    '../index.php', './index.php', 'includes/../index.php',
    'includes//auth.php', 'includes/auth.php/', 'includes/config.local.php.',
    'includes/config.local.php ', 'includes /auth.php', 'file.php:secret',
    "assets/a\0.php", "assets/a\n.php", 'file?.php', 'file*.php',
];

$checks = 0;
$failures = [];
foreach ([true => $allowed, false => $disallowed] as $expected => $paths) {
    foreach ($paths as $path) {
        // Exercise the same policy under both separator styles and ASCII cases.
        foreach (array_unique([$path, str_replace('/', '\\', $path), strtoupper($path)]) as $variant) {
            $checks++;
            if (includeReleaseFile($variant) !== (bool) $expected) {
                // All names above are synthetic; never print inspected local files.
                $failures[] = 'Unexpected ' . ($expected ? 'exclusion: ' : 'inclusion: ')
                    . json_encode($variant, JSON_UNESCAPED_SLASHES);
            }
        }
    }
}
$checks++;
if (normalizeReleasePath('includes\\auth.php') !== 'includes/auth.php') {
    $failures[] = 'Windows path normalization failed.';
}
if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}
echo "PASS: {$checks} release-filter checks; no database or configuration loaded.\n";
