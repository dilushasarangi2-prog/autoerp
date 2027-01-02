<?php

declare(strict_types=1);

use Illuminate\Database\Connectors\PostgresConnector;

final class StageCheckFailure extends RuntimeException
{
    public function __construct(public readonly string $check)
    {
        parent::__construct('Restricted staging check failed');
    }
}

function stageRequire(bool $ok, string $check = 'unspecified'): void
{
    if (! $ok) {
        throw new StageCheckFailure($check);
    }
}

function stageSettings(array $vars): void
{
    $required = [
        'AUTOERP_RENDER_STAGE' => 'probe',
        'APP_NAME' => 'AutoERP',
        'APP_ENV' => 'staging',
        'APP_DEBUG' => 'false',
        'APP_TIMEZONE' => 'Asia/Colombo',
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => 'aws-1-eu-west-1.pooler.supabase.com',
        'DB_PORT' => '5432',
        'DB_DATABASE' => 'postgres',
        'DB_USERNAME' => 'autoerp_stage_probe.dlcqhnvytgtyqkxlpvwj',
        'DB_SEARCH_PATH' => 'autoerp',
        'DB_SSLMODE' => 'verify-full',
        'PGSSLROOTCERT' => '/etc/secrets/pooler-ca.pem',
        'SESSION_DRIVER' => 'file',
        'SESSION_COOKIE' => 'autoerp_stage_session',
        'SESSION_SECURE_COOKIE' => 'true',
        'SESSION_HTTP_ONLY' => 'true',
        'CACHE_STORE' => 'file',
        'QUEUE_CONNECTION' => 'discard',
        'QUEUE_FAILED_DRIVER' => 'null',
        'MAIL_MAILER' => 'array',
        'BROADCAST_CONNECTION' => 'null',
        'FILESYSTEM_DISK' => 'local',
        'LOG_CHANNEL' => 'null',
        'TENANT_LOCAL_FALLBACK_ENABLED' => 'false',
        'AUTH_TENANT_REFRESH_COOKIE_SECURE' => 'true',
        'AUTH_PLATFORM_REFRESH_COOKIE_SECURE' => 'true',
        'AUTOERP_CURRENCY_CODE' => 'LKR',
        'PDF_DRIVER' => 'dompdf',
    ];
    foreach ($required as $name => $value) {
        stageRequire(($vars[$name] ?? null) === $value, 'env:'.$name);
    }
    foreach (['DB_URL', 'DATABASE_URL', 'PGSERVICE', 'PGSERVICEFILE', 'PGHOSTADDR', 'PGOPTIONS', 'PGPASSWORD', 'PGPASSFILE', 'PGSSLKEY', 'MAIL_URL', 'MAIL_PASSWORD', 'AWS_SECRET_ACCESS_KEY', 'REDIS_URL', 'APP_CONFIG_CACHE', 'TRUSTED_PROXIES'] as $name) {
        stageRequire(empty($vars[$name]), 'forbidden-env:'.$name);
    }
    stageRequire(! empty($vars['DB_PASSWORD']), 'env:DB_PASSWORD');
    $key = $vars['APP_KEY'] ?? '';
    stageRequire(str_starts_with($key, 'base64:') && strlen((string) base64_decode(substr($key, 7), true)) === 32, 'env:APP_KEY');
    $host = $vars['TENANT_CENTRAL_HOSTS'] ?? '';
    stageRequire((bool) preg_match('/^[a-z0-9][a-z0-9-]*\.onrender\.com$/D', $host), 'env:TENANT_CENTRAL_HOSTS');
    stageRequire(($vars['APP_URL'] ?? '') === 'https://'.$host && $vars['APP_URL'] === ($vars['PLATFORM_PUBLIC_URL'] ?? ''), 'env:APP_URL/PLATFORM_PUBLIC_URL');
}

function stageProbe(array $config): void
{
    $db = (new PostgresConnector)->connect($config);
    $db->exec('BEGIN READ ONLY');
    try {
        $sql = <<<'SQL'
SELECT current_user='autoerp_stage_probe' AND session_user=current_user
 AND current_database()='postgres' AND current_schema()='autoerp'
 AND current_setting('transaction_read_only')='on'
 AND current_setting('default_transaction_read_only')='on'
 AND NOT (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls OR rolinherit)
 AND NOT has_schema_privilege('autoerp','CREATE')
 AND NOT has_schema_privilege('public','CREATE')
 AND NOT has_database_privilege(current_database(),'CREATE')
 AND NOT EXISTS (SELECT FROM pg_auth_members WHERE member=r.oid)
 AND NOT EXISTS (
  SELECT FROM pg_class c WHERE c.relnamespace='autoerp'::regnamespace
  AND CASE WHEN c.relkind='S' THEN has_sequence_privilege(c.oid,'USAGE,SELECT,UPDATE')
  WHEN c.relkind IN ('r','v','p','f','m') THEN has_any_column_privilege(c.oid,'SELECT,INSERT,UPDATE,REFERENCES')
   OR has_table_privilege(c.oid,'DELETE,TRUNCATE,TRIGGER,MAINTAIN')
  ELSE false END)
 AND NOT EXISTS (SELECT FROM pg_proc WHERE pronamespace='autoerp'::regnamespace)
FROM pg_roles r WHERE rolname=current_user
SQL;
        stageRequire($db->query($sql)->fetchColumn() === true, 'database-policy');
    } finally {
        $db->exec('ROLLBACK');
    }
}
