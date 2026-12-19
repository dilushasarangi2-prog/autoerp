# AutoERP API authentication incident audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Conclusion

**Current defect.** AutoERP writes authentication deadlines as UTC clock values and reads timezone-free database values using `APP_TIMEZONE`. In the affected environment, `Asia/Colombo` shifted the interpreted access-token deadline 5 hours and 30 minutes earlier. The one-hour platform token therefore failed its first protected request. The same mismatch affects tenant authentication. [Audit log](../../storage/logs/laravel.log#L1) · [UTC clock](../../app/Modules/Core/Support/SystemClock.php#L20) · [Application timezone](../../config/app.php#L78)

This audit rechecked the local incident and the active code at `cacd5426d`. It inventoried all 1,270 registered routes and traced the shared Auth boundary from frontend requests through routing, credential verification, token persistence, guard validation, refresh and retry. The [earlier audit](2026-12-19-api-authentication-rejection-audit.md) contains additional historical run details.

## Incident reconstruction

| Event on 2026-12-19 | Verified value |
| --- | --- |
| Successful platform login and token issuance | `16:03:13 UTC`, or `21:33:13` Colombo time |
| MariaDB stored access expiry | `17:03:13` in a `DATETIME` column |
| Intended access expiry | `17:03:13 UTC`, or `22:33:13` Colombo time |
| Eloquent interpreted access expiry | `17:03:13+05:30`, or `11:33:13 UTC` |
| First protected requests | At `21:33:14` Colombo time, `GET /api/v1/platform/tenants` and `GET /api/v1/currencies/lookup` returned 401 |
| Token rotation | At `16:03:15 UTC`, the original refresh token was marked rotated and the original access token was revoked. The replacement access token had the same expiry shift. |

The two support references matched `local` notices with reason `AUTH_TOKEN_EXPIRED`. The public protected-route response uses `AUTHENTICATION_FAILED` and `WWW-Authenticate: Bearer`. The separate refresh response exposes `AUTH_TOKEN_EXPIRED` and clears the refresh cookie. The supplied log also contains 20 `testing` expiry notices and 12 `testing` missing-bearer notices. Its later `MySqlBuilder::getDatabases` exception is a separate standard-input PHP command failure. [Log handler](../../bootstrap/app.php#L98) · [Platform refresh controller](../../app/Modules/Auth/Http/Controllers/PlatformAuthController.php#L60)

## End-to-end trace

1. The platform tenant page requests the tenant list and currency lookup with the shared Axios client. The effective `VITE_API_BASE_URL` is same-origin. The client attaches the current bearer token to protected requests. An eligible 401 triggers one realm-specific, credentialed refresh and one retry if it receives a replacement access token. [Tenant API](../../resources/js/modules/tenant/tenantApi.ts#L89) · [API interceptor](../../resources/js/shared/api/apiClient.ts#L35) · [Refresh coordinator](../../resources/js/shared/api/authRefreshCoordinator.ts#L102)
2. Runtime registration exposes 1,248 versioned routes across 29 action groups. The tenant bearer guard covers 1,138 routes, the platform guard covers 92, four accept either, and 14 use other middleware. The 22 remaining registrations cover web, device, documentation, health, domain probe and storage routes. Four web invoice-print and PDF routes also use the tenant bearer guard. Both reported requests enter bearer validation. The tenant list checks `platform.tenants.view` after authentication, and currency lookup accepts both realms. The checked-in Apache rules forward `Authorization` to PHP. The recorded expiry reason confirms the bearer value reached server validation. [Auth routes](../../app/Modules/Auth/Routes/api.php) · [Tenant routes](../../app/Modules/Tenant/Routes/api.php#L63) · [Lookup routes](../../app/Modules/ReferenceData/Routes/api.php#L41) · [Web routes](../../routes/web.php#L26) · [Apache rules](../../public/.htaccess#L8)
3. Login verifies the selected tenant or platform account's password credential and writes the session and issued tokens. Live login history shows one successful platform login in the incident window. Effective settings were an uncached local configuration, a 3,600-second access TTL, a 30-second refresh grace window, MariaDB 10.4.32, a database cache and same-origin API requests. The environment template also selects `Asia/Colombo`. All 17 `auth:readiness` checks passed, including effective application key validation, database, schema, cache, both request guards, cookie settings and service bindings. Readiness verifies configuration and wiring. A protected request using a newly issued token tests the timestamp round trip. [Platform login](../../app/Modules/Auth/Services/PlatformAuthenticationService.php#L71) · [Tenant login](../../app/Modules/Auth/Services/TenantAuthenticationService.php#L87) · [Env template](../../.env.example#L28) · [Auth configuration](../../app/Modules/Auth/Config/auth.php#L21) · [Readiness checks](../../app/Modules/Auth/Services/Readiness/AuthReadinessService.php#L47)
4. The token service adds the TTL to the UTC clock. Eloquent serializes the date object into the column's timezone-free format. On reload, the ordinary `immutable_datetime` cast parses that string without an explicit UTC timezone. Laravel has already set PHP's default timezone to `Asia/Colombo`. The expiry check then correctly compares two Unix timestamps, one of which represents the wrong instant. Guard validation reaches that comparison after locating and matching the supplied token. [Token issuance](../../app/Modules/Auth/Services/PlatformTokenService.php#L267) · [Token columns](../../app/Modules/Auth/Database/Migrations/2026_06_12_031017_create_auth_platform_access_tokens_table.php#L30) · [Model casts](../../app/Modules/Auth/Models/AuthPlatformAccessTokenModel.php#L35) · [Expiry comparison](../../app/Modules/Auth/Services/Security/TokenValueParser.php#L34) · [Laravel date casts](https://laravel.com/docs/12.x/eloquent-mutators#date-casting)
5. Refresh receives and validates the cookie, then commits rotation. The controller validates the replacement access token to construct the response. Hydration shifts the new expiry by the same amount, so that check returns 401 and the controller clears the cookie. The client then invalidates its stored session. This accounts for the failed retry even though the database recorded a replacement token. [Guard failure reason](../../app/Modules/Auth/Providers/AuthServiceProvider.php#L181) · [Platform refresh](../../app/Modules/Auth/Http/Controllers/PlatformAuthController.php#L60) · [Tenant refresh](../../app/Modules/Auth/Http/Controllers/TenantAuthController.php)

## Controlled verification

The platform replay used the Laravel HTTP kernel, a synthetic platform operator with its standard permissions, and disposable databases. The replay was held constant apart from `APP_TIMEZONE`.

| Engine and timezone | Login | Tenant list | Currency lookup | Refresh | Retry using replacement |
| --- | --- | --- | --- | --- | --- |
| SQLite 3.39.2, `Asia/Colombo` | 200 | 401 | 401 | 401, cookie cleared | No token returned |
| SQLite 3.39.2, `UTC` | 200 | 200 | 200 | 200 | Both 200 |
| MariaDB 10.4.32, `Asia/Colombo` | 200 | 401 | 401 | 401, cookie cleared | No token returned |
| MariaDB 10.4.32, `UTC` | 200 | 200 | 200 | 200 | Both 200 |

On both engines, the UTC control accepted the token one second before its real expiry and returned 401 at expiry. A normal refresh then succeeded. A separate SQLite replay with a synthetic verified tenant hostname reproduced `AUTH_TOKEN_EXPIRED` on tenant `/me` and currency lookup and verified the same refresh-cookie failure. Under UTC, tenant login, both requests, refresh and the retried `/me` returned 200. Both existing SQLite login-flow tests also failed at the first authenticated request under Colombo and passed under UTC with 25 assertions. [Login-flow tests](../../tests/Feature/Auth/AuthLoginFlowTest.php)

The full backend suite passed on in-memory SQLite with UTC (1,725 tests, 18,416 assertions). The full frontend suite passed (844 tests in 189 files), as did TypeScript, ESLint, Pint and the Vite production build. The MariaDB coverage was the focused incident replay and real expiry boundary. [Verification record](../changes/2026-12-19-api-authentication-end-to-end-audit.md)

Composer platform requirements passed on PHP 8.2.12. The locked versions were Laravel 12.74.0, Carbon 3.15.1, Symfony HTTP Foundation and HTTP Kernel 7.4.24, and Axios 1.21.1. Fresh advisory checks reported 43 Composer advisories across 12 packages and two transitive npm advisories. The two-engine timezone comparison held these dependencies fixed and isolated the cause of the 401s. [Composer lock](../../composer.lock) · [npm lock](../../package-lock.json)

## Separate OAuth exchange finding

**Current defect.** A synthetic tenant at a verified hostname successfully obtained an authorization code under UTC. Submitting that code to `POST /api/v1/auth/oauth/token` returned `500 UNEXPECTED_ERROR` whether read under UTC or Colombo. The route's tenant-resolution middleware had already entered the trusted tenant context. `OAuthAuthorizationService::exchange()` then called `runAsControlPlane()`, which deliberately throws when tenant scope is active. The exception occurred before expiry or client validation. Resolve and lock the code inside the already-resolved tenant's scope. Retain the tenant isolation guard and validate exchange at the HTTP boundary. [Tenant middleware](../../app/Modules/Core/Http/Middleware/ResolveCurrentTenantMiddleware.php#L65) · [OAuth lookup](../../app/Modules/Auth/Services/OAuthAuthorizationService.php#L105) · [Context guard](../../app/Modules/Core/Support/TenantExecutionContext.php#L63)

Reading the same synthetic authorization-code row also reproduced the 5-hour, 30-minute re-interpretation of `expires_at`. Include these code deadlines in the UTC persistence fix along with the token and session deadlines. [Authorization-code model](../../app/Modules/Auth/Models/AuthAuthorizationCodeModel.php#L30)

## Recovery and permanent correction

1. For immediate login recovery, verify business-date defaults and set `localization.timezone` for affected workspaces where needed. Then set `APP_TIMEZONE=UTC`, clear or rebuild Laravel configuration cache as appropriate, restart long-running PHP processes and sign in again. Confirm the two protected endpoints and refresh using the new session. [Workspace timezone resolution](../../app/Modules/Configuration/Services/TimezoneResolver.php#L37) · [Laravel configuration caching](https://laravel.com/docs/12.x/configuration#configuration-caching)
2. In the Auth module, explicitly convert date objects to UTC on write and interpret timezone-free timestamps as UTC on read for both realms. Start with token and session issue, activity and expiry fields and authorization-code expiry. Preserve nullability, immutable values and the existing lifetime and response contracts. Verify how `TIMESTAMP` fields such as rotation and revocation round-trip with the actual MariaDB connection timezone before changing those mappings. Keep existing UTC `DATETIME` values and verify storage history before any deployment-wide data correction. [Token and session migrations](../../app/Modules/Auth/Database/Migrations) · [MariaDB `DATETIME`](https://mariadb.com/docs/server/reference/data-types/date-and-time-data-types/datetime)
3. Verify fresh login and both incident endpoints, real expiry, refresh and retry, rotation grace, tenant separation, and OAuth exchange under UTC and Colombo on SQLite and MySQL or MariaDB. Include stored values created before the fix. Add a non-UTC Auth CI job and a login-to-protected-route deployment smoke check so a passing readiness probe cannot mask this failure. [Current CI jobs](../../.github/workflows/laravel.yml)

The live incident records were read without inspecting passwords, bearer values or cookie values. The readiness probe used a temporary cache entry and replay writes were isolated. The original browser network capture and any deployed reverse-proxy trace were unavailable. This is an incident audit of the shared authentication boundary, with project-wide route inventory and automated coverage. Application behavior and the local `.env` were left as-is.
