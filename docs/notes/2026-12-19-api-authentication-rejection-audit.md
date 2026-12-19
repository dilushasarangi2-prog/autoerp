# API authentication rejection audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Finding

**Current defect.** AutoERP persists UTC authentication timestamps in timezone-free database columns. Eloquent reads the timestamps in Laravel's application timezone, which is `Asia/Colombo` in both the local configuration and the environment template. This moves the effective expiry 5 hours and 30 minutes earlier. The configured one-hour access token therefore fails its first protected request. [Application timezone](../../config/app.php#L78) · [Environment defaults](../../.env.example#L28) · [UTC clock](../../app/Modules/Core/Support/SystemClock.php#L20) · [Platform access token migration](../../app/Modules/Auth/Database/Migrations/2026_06_12_031017_create_auth_platform_access_tokens_table.php#L30) · [Model casts](../../app/Modules/Auth/Models/AuthPlatformAccessTokenModel.php#L34) · [Expiry comparison](../../app/Modules/Auth/Services/Security/TokenValueParser.php#L34)

## Incident evidence

The two local notices at 21:33:14 Colombo time are HTTP 401s on `GET /api/v1/platform/tenants` and `GET /api/v1/currencies/lookup`. Both record `AUTH_TOKEN_EXPIRED`. The local database records one successful platform login at 21:33:13, one active platform session, and an access token issued at the login time. The timestamp columns contain UTC clock values without offsets. [Log entries](../../storage/logs/laravel.log#L1) · [API error handler](../../bootstrap/app.php#L98)

| Evidence | Value |
| --- | --- |
| First token expiry stored in MariaDB | `2026-12-19 17:03:13` |
| Intended expiry in Colombo | `2026-12-19 22:33:13+05:30` |
| Expiry read by Eloquent | `2026-12-19 17:03:13+05:30` |
| Protected requests rejected | `2026-12-19 21:33:14+05:30` |
| Token rotation recorded in MariaDB | `2026-12-19 21:33:15+05:30` |

The platform controller accepts the refresh cookie and rotates the tokens. It then validates the replacement to build the response. The same datetime cast makes that validation fail, so the refresh endpoint returns a typed `AUTH_TOKEN_EXPIRED` 401 and clears the cookie. The failed refresh response therefore has a different error handler from the two protected requests. The local database shows the original access token revoked by rotation and the active replacement with the same timezone error. An isolated request sequence reproduced the 401 and cookie clearing. [Platform token rotation](../../app/Modules/Auth/Services/PlatformTokenService.php#L149) · [Platform refresh controller](../../app/Modules/Auth/Http/Controllers/PlatformAuthController.php#L60)

The remaining 32 authentication notices in the supplied log are from `testing`. Twenty record `AUTH_TOKEN_EXPIRED` and twelve record `bearer_missing`. The focused login tests reproduce premature expiry for both authentication realms with the configured timezone. Existing guest tests deliberately generate some missing-bearer notices. [Log entries](../../storage/logs/laravel.log#L3) · [Login flow tests](../../tests/Feature/Auth/AuthLoginFlowTest.php#L34) · [Guest checks](../../tests/Feature/User/UserQuickAccessApiTest.php#L447)

The later `MySqlBuilder::getDatabases` exception at 21:46:56 originated in a standard-input PHP command. [Log entry](../../storage/logs/laravel.log#L35)

## End-to-end review

| Boundary | Evidence |
| --- | --- |
| API registration | The route inventory contains 1,248 versioned routes across 29 action groups. Of those, 1,138 use the tenant bearer guard, 92 use the platform bearer guard, four accept either, and 14 use other middleware. The tenant list uses `platform-api` and the tenant-view permission. Currency lookup accepts either bearer guard. Both incident requests reach bearer validation before business logic. [Tenant routes](../../app/Modules/Tenant/Routes/api.php#L52) · [Reference routes](../../app/Modules/ReferenceData/Routes/api.php#L20) |
| React client | The tenant administration page loads both endpoints through the shared API client. The configured API origin is same-origin. The interceptor handles an eligible 401 by refreshing through the platform endpoint and retrying once when refresh returns a token. The refresh client sends credentials and invalidates the local session on terminal authentication failure. [Tenant administration page](../../resources/js/modules/tenant/PlatformTenantsPage.tsx#L106) · [API interceptor](../../resources/js/shared/api/apiClient.ts#L89) · [Refresh coordinator](../../resources/js/shared/api/authRefreshCoordinator.ts#L100) |
| Credential and configuration checks | Live `auth:readiness` passed all 17 checks, covering the application key, MariaDB connection, schema, cache, both guards, refresh-cookie configuration and authentication service bindings. The local platform login succeeded and created a session just before the incident. The active access TTL was 3,600 seconds. The PHP timezone was `Asia/Colombo` and the Auth clock returned UTC. |
| Timestamp storage | The access-token, session, and refresh models in both realms use ordinary immutable datetime casts. Auth consumers also compare hydrated session deadlines, refresh rotation timestamps, and OAuth authorization-code deadlines. Review those fields together when implementing the fix. [Tenant token service](../../app/Modules/Auth/Services/TenantTokenService.php#L349) · [Platform token service](../../app/Modules/Auth/Services/PlatformTokenService.php#L267) · [OAuth code validation](../../app/Modules/Auth/Services/OAuthAuthorizationService.php#L142) |
| Related dependencies | The lockfiles select Laravel Framework 12.74.0, Carbon 3.15.1, Symfony HTTP Foundation 7.4.24, and Axios 1.21.1. Composer platform requirements passed. Composer reported 43 advisories across 12 packages. npm reported two advisories, in `minimatch` and `semver`. The HTTP reproducer held the dependencies fixed and changed only the timezone. [Composer lock](../../composer.lock) · [npm lock](../../package-lock.json) |

## Recommended fix

1. Make the Auth module round-trip token and session instants as UTC regardless of the Laravel default timezone. Use explicit UTC-aware model casts or equivalent field-level persistence for the relevant date fields in both realms. Interpret the existing incident's UTC `DATETIME` values as UTC on read. Review MySQL `TIMESTAMP` columns separately before adjusting any connection timezone. Cover authorization-code expiry, refresh rotation, activity checks, and audit timestamps where they share the same storage convention.
2. Add CI coverage with `APP_TIMEZONE=Asia/Colombo` for fresh login, first authenticated request, legitimate expiry, refresh and retry, and refresh-rotation grace. Check the configured expiry boundaries in UTC and in the non-UTC timezone on SQLite and MySQL or MariaDB.
3. If immediate recovery is needed, the isolated control verified that `APP_TIMEZONE=UTC` restores this flow. Check the application's business-date fallbacks and set the required `localization.timezone` for affected workspaces before changing the app-wide setting. Refresh Laravel's configuration cache if the deployment uses one, restart long-lived PHP processes, and sign in again. [Workspace timezone setting](../../app/Modules/Configuration/Constants/ConfigurationKey.php#L17) · [Timezone resolution](../../app/Modules/Configuration/Services/TimezoneResolver.php#L40)

## Verification

| Check | Result |
| --- | --- |
| `php artisan auth:incident` for both references | Both local records found with `AUTH_TOKEN_EXPIRED`. |
| `php artisan auth:readiness` | All 17 checks passed against the current local MariaDB environment. |
| `AuthLoginFlowTest` on in-memory SQLite | With `Asia/Colombo`, both post-login profile requests failed with 401 and `AUTH_TOKEN_EXPIRED`. With UTC, both tests passed with 25 assertions. |
| Isolated Laravel HTTP requests on SQLite | Colombo returned 200 for login, 401 for both incident endpoints, and 401 for refresh with cookie clearing. UTC returned 200 throughout, including both endpoints with the replacement token. |
| Isolated Laravel HTTP requests on MariaDB 10.4.32 | Colombo reproduced the same login, protected-route and refresh statuses and cookie clearing. UTC returned 200 for login, both protected routes, refresh, and both requests with the replacement token. |
| Actual access-token expiry in the UTC SQLite control | The tenant list returned 200 one second before expiry and 401 at expiry. Refresh returned 200, followed by 200 for both routes with the new token. |
| Backend Auth feature and unit suites on SQLite with UTC | 25 tests passed with 238 assertions. |
| Full backend suite on SQLite with UTC | All 1,725 tests passed with 18,416 assertions. |
| Focused UTC contract and migration checks | 11 tests passed with 129 assertions, covering login, refresh rotation, API errors, route middleware, migration baseline, and historical retention. |
| Workspace timezone and rental civil-date tests with UTC application timezone | Nine tests passed with 33 assertions. This checks the named paths. The deployed workspace settings still need review before applying the workaround. |
| Vitest for the shared API client, Auth, and Tenant modules | 75 tests passed across 19 files. |
| Full Vitest suite | 844 tests passed across 189 files. |
| Vite production build | Passed with output directed to an ignored directory. |
| TypeScript type check | Passed with a 2,304 MiB Node heap after the default-heap run exhausted memory. |
| ESLint for `resources/js` | Passed. |
| PHP style | Full Pint flagged only the temporary PHP audit probe. The probe was retired as an ignored text file, and `pint --test --dirty` passed. |
| Markdown lint | The repository glob reported 3,705 issues in 278 existing files. Neither new audit file had a lint finding. |

The audit used a disposable platform operator for request reproduction and read authentication timestamps and statuses from the local database. The original browser network capture and a deployed proxy trace were unavailable. Tracked changes consist of this audit and its change record.
