<?php

declare(strict_types=1);
use Illuminate\Foundation\Application;

// Isolate the transport check from application routes, providers, workers and .env.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
try {
    $root = dirname(__DIR__, 2);
    require $root.'/vendor/autoload.php';
    require __DIR__.'/Probe.php';
    stageSettings(getenv());
    new Application($root);
    $config = require $root.'/config/database.php';
    $db = $config['connections']['pgsql'];
    stageRequire($config['default'] === 'pgsql' && empty($db['url']) && $db['search_path'] === 'autoerp' && $db['sslmode'] === 'verify-full', 'database-config');
    stageRequire($db['username'] === getenv('DB_USERNAME') && $db['host'] === getenv('DB_HOST') && $db['sslrootcert'] === getenv('PGSSLROOTCERT'), 'database-config-env');
    stageRequire(hash_file('sha256', $db['sslrootcert']) === '700723581420dd1ac98fd7e9ac529f0ef210eadcaf87fc868a3ad7d114c2f3b7', 'ca-certificate');
    if (PHP_SAPI === 'cli') {
        stageRequire((bool) preg_match('~^[a-zA-Z0-9_-]+:\$2[aby]\$(?:1[0-5])\$[./a-zA-Z0-9]{53}$~D', trim(file_get_contents('/etc/secrets/staging.htpasswd'))), 'staging-login-file');
    }
    stageProbe($db);
    echo "OK\n";
} catch (Throwable $e) {
    if (PHP_SAPI === 'cli') {
        $check = $e instanceof StageCheckFailure ? $e->check : get_debug_type($e);
        $sqlState = $e instanceof PDOException ? ' SQLSTATE='.$e->getCode() : '';
        error_log('AutoERP staging startup check failed ['.$check.']'.$sqlState);
    }
    http_response_code(503);
    echo "Unavailable\n";
    exit(1);
}
