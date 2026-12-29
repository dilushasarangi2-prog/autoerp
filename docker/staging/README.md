# AutoERP Phase 7 Render integration readiness

**HOLD.** No service sync, deploy, secret changes or hosted SQL authorized. Use [render.staging.yaml](../../render.staging.yaml) only for a separate service. The existing [render.yaml](../../render.yaml) targets MySQL/TiDB with database sessions, cache and queues. Never import those credentials, attach production environment groups or repoint that service. The dashboard could not be inspected. Record the real service, image digest, branch, health path, startup overrides, domains, environment group names, pre-deploy jobs and rollback release before any approved action. Do not record secret values.

## Exact Render settings

Docker web service autoerp-gateb-stage, repository root, ./Dockerfile, Singapore, free, automatic deploys off, /up health path. Do not configure a pre-deploy or custom start command, persistent disk, workers or cron. Render supplies PORT. Five values below require secure input, represented by placeholders. Replace the assigned host with the actual staging host, never a production URL. Set via Render environment settings after approval. Never use real values in Git, screenshots, build arguments or client-side VITE variables.

```dotenv
AUTOERP_RENDER_STAGE=probe
APP_NAME=AutoERP
APP_ENV=staging
APP_DEBUG=false
APP_KEY=<fresh staging-only Laravel base64 key>
APP_URL=https://<assigned-service>.onrender.com
PLATFORM_PUBLIC_URL=https://<assigned-service>.onrender.com
APP_TIMEZONE=Asia/Colombo
DB_CONNECTION=pgsql
DB_HOST=aws-1-eu-west-1.pooler.supabase.com
DB_PORT=5432
DB_DATABASE=postgres
DB_USERNAME=autoerp_stage_probe.dlcqhnvytgtyqkxlpvwj
DB_PASSWORD=<new staging probe password from vault>
DB_SEARCH_PATH=autoerp
DB_SSLMODE=verify-full
PGSSLROOTCERT=/etc/secrets/pooler-ca.pem
SESSION_DRIVER=file
SESSION_COOKIE=autoerp_stage_session
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
CACHE_STORE=file
QUEUE_CONNECTION=discard
QUEUE_FAILED_DRIVER=null
MAIL_MAILER=array
BROADCAST_CONNECTION=null
FILESYSTEM_DISK=local
LOG_CHANNEL=null
TENANT_LOCAL_FALLBACK_ENABLED=false
TENANT_CENTRAL_HOSTS=<assigned-service>.onrender.com
AUTH_TENANT_REFRESH_COOKIE_SECURE=true
AUTH_PLATFORM_REFRESH_COOKIE_SECURE=true
AUTOERP_CURRENCY_CODE=LKR
PDF_DRIVER=dompdf
```

Use a fresh independent 32-byte application key encoded with the Laravel base64 prefix. Never borrow the existing .env or a Supabase administrator, service-role or API key. Leave DB_URL, DATABASE_URL, PGHOSTADDR, PGSERVICE, PGSERVICEFILE, PGPASSWORD, PGPASSFILE, PGSSLKEY, PGOPTIONS, TRUSTED_PROXIES, APP_CONFIG_CACHE, REDIS_URL, mail and external provider credentials unset. Keep build-time public URLs empty. Never run composer setup, composer create-project hooks, migrations, seeders, permission sync, queue workers or scheduler.

Two [Render secret files](https://render.com/docs/configure-environment-variables) are required at runtime only.

- /etc/secrets/pooler-ca.pem must match SHA-256 700723581420DD1AC98FD7E9AC529F0EF210EADCAF87FC868A3AD7D114C2F3B7. Check current validity independently and rotate the reviewed pin before expiry. Laravel passes the explicit root to libpq. Stop on any trust failure.
- /etc/secrets/staging.htpasswd must contain one staging-only username and bcrypt hash, cost 10–15, generated offline with an interactive password prompt. Keep that password independent from database credentials. Verify HTTPS-only ingress, runtime file readability and nginx bcrypt support in the image. Do not add a public CORS exception.

## Deployment gates after approval

### Source, cost and image gate

The local-only candidate branch is `phase7-render-gateb-stage`, created from `worktree-0.0.8` HEAD 2be877cc111b8475546d0aa108c44faddd28120c. It is separate from the screenshot-reported Render-linked `main` branch. The live GitHub head and Render-linked settings remain unverified; do not push any branch until read-only dashboard review confirms the live service still watches only `main`. Keep the two services separate and disable Blueprint auto-sync. Never run the default render.yaml for this task.

Free web compute is conditional on workspace availability. Inspect instance hours, pipeline minutes, bandwidth, workspace service limits, payment and overage controls. Budget both services together. If paid usage cannot be ruled out, stop. Free services sleep after inactivity. Do not add periodic keep-awake requests. Creating a service or syncing a Blueprint can trigger an initial deployment despite autoDeployTrigger being off. No paid pipeline, registry or persistent disk is authorized.

The [manual workflow](../../.github/workflows/gateb-image.yml) requires a reviewed full SHA matching the dispatch branch and an explicit `verified-free-covered` cost attestation; its default `not-confirmed` skips the job before a runner starts. This input is a fail-closed human gate, not an independent GitHub billing check. GitHub requires workflow_dispatch to exist on the default branch, so adding the workflow there needs a separate repository review. Before any build, inspect redacted Actions usage, included minutes, current billing period, spending limit/overage controls, runner rates, and estimate for the 20-minute job. If those do not prove the run is free and covered, do not attest or start a runner. A job timeout limits time, not billing. No CI execution until quota and spending controls are confirmed. No Render hooks, publishing, artifacts or production credentials. Dependencies require network during docker build. Runtime checks use network none, synthetic credentials and no published ports. Record the tested SHA, image ID, architecture and dependency digests. Revalidate if a mutable base image changes. A Render rebuild of the same source can yield a different image.

The script checks extensions, exclusion of private files, PHP-FPM and Nginx syntax, missing-configuration rejection, local health, Basic authentication, denial of unrelated routes and 503 when authenticated without a database. The 503 case verifies only the proxy boundary. Require an independent positive TLS/200 test in a controlled environment after separate access approval. This is not a vulnerability scan or proof of hosted access.

For a standalone Linux runner, set REVIEWED_SHA to the approved full commit hash and check out that exact revision from `phase7-render-gateb-stage` in a clean workspace. Run bash docker/staging/verify-image.sh there. A different or missing hash or branch must stop the test.

### Credential custody

After explicit provisioning approval only, validate the pinned project, role absence and original membership state before running PrepareRole.sql. The postgres administrator must have ADMIN only on autoerp_migrator with no SET or INHERIT. Stop on drift. Verify NOLOGIN, no memberships, no schema CREATE, no business reads, no writes and no sequence access after provisioning. Confirm no default privileges expose future objects. Do not reuse the existing runtime group.

After separate activation approval generate a unique high-entropy password in a password manager. Use an interactive verified TLS administrator session with SCRAM-SHA-256 and psql's hidden `\password autoerp_stage_probe` prompt. Never embed the password in SQL, command arguments, source control, CLI history or logs. Assign a short validity limit ending no later than the earlier test or retention cutoff and activate only that role. Password expiry does not end existing sessions. Test a new restricted session and review pooler identity, app permissions and read-only default before release. On expiry set NOLOGIN, inspect pooled sessions, retire credentials and verify denied reconnection under explicit approval.

Generate APP_KEY independently and use a different HTTP password. Create the one-user htpasswd file offline using an interactive bcrypt prompt with cost 12. Use a new private path and avoid overwriting existing files. Store only its hash file and the approved CA in Render Secret Files, never the backup recovery key. Do not attach shared environment groups. Confirm runtime file paths, DNS host, certificate fingerprint and exact APP_URL before activation. Ignore any default service URL until Render confirms it.

### Release sequence

1. Reconfirm the retention cutoff, backup custody, service settings and [Blueprint](https://render.com/docs/blueprint-spec) validation. Build the exact revision locally with Docker. Confirm pdo_pgsql and pdo_mysql via php -m, check php-fpm and nginx -t with mounted test secrets, verify no .env, dumps or keys in the image and prove bad CA, wrong hostname and missing configuration fail startup. The workstation lacked Docker. Do not use a hosted deploy as the first build test.
2. Under explicit identity approval verify the project and catalog over verify-full. Stop on drift or existing role. Review [PrepareRole.sql](PrepareRole.sql) with an authorized operator. It creates autoerp_stage_probe NOLOGIN with a two-connection cap, CONNECT and private-schema USAGE only. It temporarily enables the administrator to SET the schema owner and revokes that path before commit. Never run the older combined login/grant scripts. There are no business reads, writes or sequence grants. PUBLIC defaults such as temporary database objects may still apply. Do not alter managed roles.
3. Only with explicit activation approval set an expiring SCRAM password privately, enable only the probe, and verify direct identity through the [Session Pooler](https://supabase.com/docs/guides/database/connecting-to-postgres). Confirm read-only default survives pooling and that the probe cannot select business tables. Stop if settings are lost. Never connect the app as postgres. The startup check uses the actual Laravel PostgreSQL connector and config without booting full application routes.
4. After separate deployment approval, validate the new isolated service and its secret files before the first manual release. A Blueprint can create a service on sync even if subsequent automatic deployments are off. Check /up returns 204, anonymous /stage-check returns 401, authenticated GET returns only OK, POST fails, and /, /api, /login, assets and arbitrary PHP paths return 404. /up is liveness only. Watch 503s, TLS errors, 429s and pool usage. Two database connections can be exhausted by parallel probes. Stop on unexpected behavior.
5. Keep the masked schema off the Data API. Prior catalog checks found no API-role access, no RLS on 314 tables and a single tenant. Prior application denial tests do not prove cross-tenant isolation. With separate authorization use [HttpIsolation.ps1](../../docs/plans/2026-12-28-supabase-staging/gate-b/HttpIsolation.ps1) with the publishable key only. Require PGRST106 for the private schema and PGRST205 for absent public resources. Check authenticated JWT denial independently. A 401 alone is inconclusive. Review exposed schemas, policies, functions and tenant context with pooling before any broader access.
6. File sessions and file cache are ephemeral and only appropriate here for one instance. Discard queue jobs and array mail are deliberate. Nginx exposes no ERP routes. No Laravel providers, SMS adapter, outbound application HTTP client or business job executes through the probe. There is no general outbound firewall. Do not reuse this profile as a full ERP application. Credentials were excluded from the snapshot. Provision synthetic test users, two tenants and organization units in an isolated write fixture, then test both allowed and denied reads, mutations, reports and token refresh before any future expansion. Review RLS with trusted tenant context, avoiding cross-request leakage. Keep production integrations absent.

## Rollback

Before deployment stop on any failed prerequisite. After an authorized deployment failure restrict or suspend only the new staging service, disable the probe login, revoke schema USAGE and CONNECT, inspect residual sessions including pooled connections and terminate only approved probe sessions. Rotate compromised secrets. Revert to the last reviewed probe-only image and matching configuration or keep the new service suspended if no safe version exists. Confirm no active login or unintended data access. Preserve event evidence, backups and the migrated schema. No data rollback, DROP, grant broadening, or rerun of migration. Retention still ends at testing completion, seven days from migration or January 5 2027 23:59 Asia/Colombo, whichever is earliest. Plan review before 23:30 that day. No cleanup authorization implied.
