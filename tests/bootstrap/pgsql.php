<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

// Refuse implicit application settings before Laravel loads its environment.
$database = (string) getenv('DB_DATABASE');
$host = (string) getenv('DB_HOST');
$port = getenv('DB_PORT') ?: '5432';
$username = (string) getenv('DB_USERNAME');

if (getenv('DB_CONNECTION') !== 'pgsql'
    || ! preg_match('/\\A[a-zA-Z0-9_]+_test\\z/', $database)
    || ! in_array($host, ['127.0.0.1', '::1'], true)
    || ! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
    || trim($username) === ''
    || (string) getenv('DB_URL') !== '') {
    throw new RuntimeException('Set pgsql, a loopback DB_HOST, valid port, explicit DB_USERNAME and disposable *_test database with an empty DB_URL.');
}

if (! extension_loaded('pdo_pgsql')) {
    throw new RuntimeException('PostgreSQL tests require pdo_pgsql.');
}

foreach ([
    'APP_ENV' => 'testing',
    'APP_CONFIG_CACHE' => dirname(__DIR__, 2).'/bootstrap/cache/pgsql-test-'.bin2hex(random_bytes(8)).'.php',
    'DB_CONNECTION' => 'pgsql',
    'DB_DATABASE' => $database,
    'DB_HOST' => $host,
    'DB_PORT' => $port,
    'DB_USERNAME' => $username,
    'DB_PASSWORD' => (string) getenv('DB_PASSWORD'),
    'DB_URL' => '',
    'DB_SEARCH_PATH' => 'public',
    'DB_CHARSET' => 'utf8',
] as $name => $value) {
    putenv($name.'='.$value);
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
