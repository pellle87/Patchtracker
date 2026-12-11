<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_NAME', 'PatchTracker');
define('APP_VERSION', trim((string) @file_get_contents(APP_ROOT . '/VERSION')) ?: '0.00');
define('APP_REPO', 'pellle87/patchtracker');
define('DATA_DIR', getenv('PATCHTRACKER_DATA_DIR') ?: APP_ROOT . '/data');
define('IS_DOCKER', getenv('PATCHTRACKER_CONTAINER') === '1');

ini_set('display_errors', '0');
error_reporting(E_ALL);

spl_autoload_register(function (string $class): void {
    $file = __DIR__ . '/' . str_replace('\\', '/', $class) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require __DIR__ . '/helpers.php';

/**
 * Configuration: config/config.php (classic install) or environment
 * variables (Docker). Returns null when the app is not installed yet.
 */
function app_config(bool $reload = false): ?array
{
    static $cfg = false;
    if ($cfg !== false && !$reload) {
        return $cfg;
    }
    $file = APP_ROOT . '/config/config.php';
    if (is_file($file)) {
        $cfg = require $file;
    } elseif (getenv('PATCHTRACKER_DB_HOST')) {
        $cfg = [
            'db_host' => getenv('PATCHTRACKER_DB_HOST'),
            'db_port' => (int) (getenv('PATCHTRACKER_DB_PORT') ?: 3306),
            'db_name' => getenv('PATCHTRACKER_DB_NAME') ?: 'patchtracker',
            'db_user' => getenv('PATCHTRACKER_DB_USER') ?: 'patchtracker',
            'db_pass' => getenv('PATCHTRACKER_DB_PASS') ?: '',
        ];
    } else {
        $cfg = null;
    }
    return $cfg;
}

if (!defined('PT_INSTALLER')) {
    if (app_config() === null) {
        header('Location: ' . url('install.php'));
        exit;
    }
    Migrator::ensure();
    session_start_secure();
    send_security_headers();
    Lang::init();
}
