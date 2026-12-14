<?php

/**
 * Pure release policy: accepts project-relative file paths, never reads files.
 * Compare exclusions case-insensitively for Windows; retain original ZIP names.
 */
function normalizeReleasePath(string $relativePath): ?string {
    $path = str_replace('\\', '/', $relativePath);
    // Reject absolute paths, traversal, NTFS streams and Windows-ambiguous names.
    if ($path === '' || preg_match('/[\x00-\x1f\x7f<>:"|?*]/', $path)) {
        return null;
    }
    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..'
            || preg_match('/[. ]$/', $segment)) {
            return null;
        }
    }
    return $path;
}

function includeReleaseFile(string $relativePath): bool {
    $normalized = normalizeReleasePath($relativePath);
    if ($normalized === null) {
        return false;
    }
    $path = strtolower($normalized);
    $segments = explode('/', $path);
    $filename = array_pop($segments);

    // No hidden tooling/configuration directories, at any depth. Apache access
    // controls are the only deployed dotfiles; local tooling stays on disk.
    foreach ($segments as $segment) {
        if ($segment[0] === '.') {
            return false;
        }
    }
    if ($filename[0] === '.' && $filename !== '.htaccess') {
        return false;
    }

    $excludedDirectories = [
        'docs', 'dist', 'scratch', 'tests', 'tools', 'output', 'stitch_design_references',
        'tmp', 'temp', 'cache', 'caches', '__pycache__', 'node_modules', 'bower_components',
        'coverage', 'test-results', 'test-artifacts', 'playwright-report',
        'blob-report', 'artifacts', 'screenshots', 'evidence', 'reports',
        'fixtures', '__fixtures__', 'backups', 'backup', 'private',
        'sessions', 'session', 'logs', 'log',
    ];
    foreach ($segments as $segment) {
        if (in_array($segment, $excludedDirectories, true)) {
            return false;
        }
    }

    // Database exports, archives, keys, session files, logs and editor backups.
    // install.sql is the sole schema exception and remains required at runtime
    // by the administrator System check.
    if (preg_match('/\.(?:sql|log|bak|backup|old|orig|dump|zip|7z|rar|tar|tgz|gz|bz2|xz|tmp|temp|swp|swo|pem|key|p12|pfx|sqlite|sqlite3|db)$/', $filename)
        && $path !== 'db/install.sql') {
        return false;
    }
    if (($path !== 'db/install.sql'
            && preg_match('/\.(?:sql|log|bak|backup|old|orig|dump)(?:[._-].*)?$/', $filename))
        || str_ends_with($filename, '~')
        || preg_match('/^(?:sess_|error_log(?:\.|$)|debug(?:\.|$)|test_env\.|thumbs\.db$)/', $filename)
        || preg_match('/(?:^|[._-])(?:screenshot|playwright|test[_-]?evidence|fixitpro-release)(?:[._-]|$)/', $filename)
        || preg_match('/\.(?:test|spec)\.[^.]+$/', $filename)) {
        return false;
    }

    // Keep the tracked setup template, never real local configuration. .env
    // and every .env.* variant were already rejected by the dotfile rule.
    if ($path !== 'includes/config.local.example.php'
        && (preg_match('/(?:^|[._-])local\.(?:php|json|ini|ya?ml|conf|config|xml)(?:\.|$)/', $filename)
            || preg_match('/(?:^|[._-])(?:credentials?|secrets?|client[_-]secret|service[_-]account)(?:[._-]|$)/', $filename)
            || preg_match('/^config[._-](?:dev|development|prod|production|staging|test)\./', $filename)
            || $filename === 'auth.json'
            || preg_match('/(?:^|\.)env(?:\.|$)/', $filename))) {
        return false;
    }

    if (in_array('storage', $segments, true)) {
        return in_array($path, ['storage/.htaccess', 'storage/index.php'], true);
    }
    if (in_array('uploads', $segments, true)) {
        return str_starts_with($path, 'assets/uploads/')
            && ($filename === '.htaccess'
                || $path === 'assets/uploads/fixitprologo-removebg-preview.png');
    }
    if (str_starts_with($path, 'db/')) {
        return in_array($path, ['db/install.sql', 'db/.htaccess'], true);
    }
    // Development-only demo seeders can contain reusable credentials and
    // synthetic records; keep them out of deployable release archives.
    if (str_starts_with($path, 'database/seeds/')) {
        return false;
    }
    if ($path === 'database_schema_and_erd.txt'
        || (str_ends_with($path, '.md') && $path !== 'readme.md')) {
        return false;
    }

    return true;
}
