<?php

declare(strict_types=1);
use Illuminate\Foundation\Application;
use Illuminate\Queue\NullQueue;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$step = 'bootstrap';
try {
    $root = dirname(__DIR__, 2);
    require $root.'/vendor/autoload.php';
    require __DIR__.'/Probe.php';
    new Application($root);
    $yaml = file_get_contents($root.'/render.staging.yaml');
    preg_match_all('/^      - key: (\w+)\R        (?:value: "([^"]+)"|sync: false)$/m', str_replace("\r", '', $yaml), $matches, PREG_SET_ORDER);
    $vars = [];
    foreach ($matches as $m) {
        stageRequire(! isset($vars[$m[1]]));
        $vars[$m[1]] = $m[2] ?? '';
    }
    stageRequire(count($vars) === substr_count($yaml, '- key: '));
    $vars['APP_KEY'] = 'base64:'.base64_encode(random_bytes(32));
    $vars['DB_PASSWORD'] = bin2hex(random_bytes(32));
    $vars['TENANT_CENTRAL_HOSTS'] = 'example.onrender.com';
    $vars['PLATFORM_PUBLIC_URL'] = $vars['APP_URL'] = 'https://example.onrender.com';
    $step = 'blueprint';
    stageSettings($vars);
    foreach (['DB_USERNAME' => 'postgres', 'DB_SSLMODE' => 'prefer', 'APP_DEBUG' => 'true', 'DB_URL' => 'override', 'PGHOSTADDR' => '127.0.0.1', 'DB_SEARCH_PATH' => 'public', 'MAIL_MAILER' => 'smtp', 'QUEUE_CONNECTION' => 'sync', 'TENANT_LOCAL_FALLBACK_ENABLED' => 'true', 'APP_KEY' => '', 'PGSSLROOTCERT' => '', 'SESSION_DRIVER' => 'database'] as $k => $v) {
        try {
            stageSettings([$k => $v] + $vars);
            throw new LogicException('Accepted unsafe setting');
        } catch (RuntimeException) {
        }
    }
    try {
        stageRequire(false, 'env:APP_KEY');
        throw new LogicException('Missing setting was accepted');
    } catch (StageCheckFailure $e) {
        stageRequire($e->check === 'env:APP_KEY' && $e->getMessage() === 'Restricted staging check failed', 'safe-diagnostic-label');
    }
    foreach ($vars as $k => $v) {
        putenv($k.'='.$v);
        $_ENV[$k] = $v;
        $_SERVER[$k] = $v;
    }
    $step = 'framework';
    $db = (require $root.'/config/database.php')['connections']['pgsql'];
    stageRequire($db['sslmode'] === 'verify-full' && $db['search_path'] === 'autoerp' && $db['sslrootcert'] === $vars['PGSSLROOTCERT']);
    stageRequire((require $root.'/config/queue.php')['connections']['discard']['driver'] === 'null');
    stageRequire((require $root.'/config/session.php')['driver'] === 'file');
    stageRequire((require $root.'/config/cache.php')['default'] === 'file');
    stageRequire((require $root.'/config/mail.php')['default'] === 'array');
    stageRequire((require $root.'/config/app.php')['debug'] === false);
    $queue = new NullQueue;
    $queue->push(static function () {
        throw new LogicException('Unexpected job execution');
    });
    $blocked = file_get_contents($root.'/docker/staging/nginx.conf.template');
    stageRequire(str_contains($blocked, 'location / { return 404; }') && str_contains($blocked, 'auth_basic_user_file /run/staging.htpasswd;'));
    stageRequire(! str_contains($blocked, 'index.php') && ! str_contains($blocked, 'proxy_pass'));
    $startup = file_get_contents($root.'/docker/entrypoint.sh');
    stageRequire(! preg_match('/artisan\s+(?:migrate|db:seed|queue:|schedule:)|composer\s+setup/', $startup.file_get_contents($root.'/Dockerfile')));
    stageRequire(str_contains($yaml, 'autoDeployTrigger: "off"'));
    echo "Blueprint, Laravel config, 12 negative controls and safe diagnostic labels passed\n";
    if (($argv[1] ?? '') === 'loopback') {
        $step = 'isolated TLS';
        $dir = realpath(getenv('PROBE_TEST_PATH'));
        stageRequire($dir && preg_match('/^render_test_[a-f0-9]{32}$/D', basename($dir)));
        $dir = str_replace('\\', '/', $dir);
        $db['host'] = '127.0.0.1';
        $db['port'] = (int) getenv('PGPORT');
        $db['username'] = 'autoerp_stage_probe';
        $db['password'] = getenv('PROBE_TEST_PASSWORD');
        $db['sslrootcert'] = $dir.'/server.crt';
        $db['url'] = null;
        stageRequire($db['port'] >= 51000 && $db['port'] <= 60000 && $db['password']);
        stageProbe($db);
        echo "Laravel TLS restricted role PASS\n";
        $step = 'negative TLS';
        try {
            stageProbe(['sslrootcert' => $dir.'/wrong.crt'] + $db);
            throw new LogicException;
        } catch (PDOException $e) {
            stageRequire(str_contains(strtolower($e->getMessage()), 'certificate verify failed'));
        }
        echo "Untrusted CA rejected\n";
    }
} catch (Throwable $e) {
    foreach (['certificate verify failed', 'does not match', 'password authentication failed', 'does not exist', 'SSL error', 'could not connect', 'could not read', 'connection refused', 'no password supplied', 'invalid connection option', 'sslmode value', 'requires a valid client certificate', 'could not load', 'permission denied'] as $category) {
        if (str_contains(strtolower($e->getMessage()), strtolower($category))) {
            echo $category."\n";
        }
    }
    echo 'FAIL '.$step.' '.get_class($e).' '.basename($e->getFile()).' '.$e->getLine()."\n";
    exit(1);
}
