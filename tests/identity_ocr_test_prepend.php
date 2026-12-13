<?php
if (!defined('AUTHORIZED_DATABASES')) {
    define('AUTHORIZED_DATABASES', [
        'skilledworker_backupdb',
        'skilledworker_backupdb_test',
        'fixitpro_identity_ocr_clean_test',
    ]);
}

putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=3307');
putenv('DB_NAME=fixitpro_identity_ocr_clean_test');
