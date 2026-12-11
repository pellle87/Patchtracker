<?php
declare(strict_types=1);

// Creates or migrates the database schema. Used by the Docker entrypoint.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('PT_INSTALLER', true);
require __DIR__ . '/../bootstrap.php';

if (app_config() === null) {
    fwrite(STDERR, "No database configuration (config/config.php or PATCHTRACKER_DB_* variables)\n");
    exit(1);
}
try {
    Db::pdo();
    Migrator::run();
    Crypto::encrypt('init'); // creates the encryption key in the data folder on first start
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
echo 'Schema at ' . APP_VERSION . "\n";
