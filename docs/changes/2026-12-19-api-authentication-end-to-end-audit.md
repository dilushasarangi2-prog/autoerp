# API authentication end-to-end audit

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>

## Reason

The local platform tenant list and currency lookup rejected a newly issued bearer token. The end-to-end audit at `cacd5426d` confirmed that Eloquent interpreted UTC token expiry values in `Asia/Colombo`. The audit also reproduced a distinct OAuth exchange 500 from an attempted control-plane lookup inside trusted tenant scope. [Full audit and recovery options](../notes/2026-12-19-api-authentication-deep-audit.md)

## Affected files

| File | Change |
| --- | --- |
| [Authentication incident audit](../notes/2026-12-19-api-authentication-deep-audit.md) | Records the incident timeline, full route inventory summary, environment and credential checks, frontend and backend authentication paths, dependency results and separate OAuth finding. |
| This record | Records audit scope and verification. |

## Verification

| Check | Result |
| --- | --- |
| `php artisan auth:incident` and `php artisan auth:readiness` | Both incident references matched, and all 17 readiness checks passed on the active local environment. A limited read of the existing MariaDB records confirmed the login and token timestamps. |
| Full live route inventory | 1,270 registered routes, including 1,248 versioned routes in 29 action groups. |
| Disposable Laravel HTTP stack, SQLite 3.39.2 and MariaDB 10.4.32 | Login returned 200 in both timezones. Colombo returned 401 for both incident routes and refresh. UTC returned 200 for both routes, refresh and subsequent retries. Both UTC controls returned 200 one second before expiry and 401 at expiry. All disposable MariaDB schemas were removed. |
| Verified tenant host on SQLite | Colombo returned 401 for tenant `/me`, currency lookup and refresh after successful login. UTC returned 200 for those requests and `/me` after refresh. An issued OAuth authorization code could be hydrated with the same 5-hour, 30-minute shift. Exchange returned 500 at the tenant context guard with either timezone. |
| `php vendor/bin/phpunit --do-not-cache-result` on in-memory SQLite with `APP_TIMEZONE=UTC` | 1,725 tests passed with 18,416 assertions. |
| `npm test` | 844 tests passed across 189 files. |
| `npm run typecheck`, `npm run lint`, `npm run build` and `php vendor/bin/pint --test --quiet` | Passed. TypeScript used a 2,304 MiB Node heap and Vite used a temporary output directory. |
| `composer check-platform-reqs`, `composer audit --locked --format=json` and `npm audit --json` | PHP platform requirements passed. The current dependency audit reported 43 Composer advisories and two npm advisories. |

The current browser-session network capture and deployed proxy trace were unavailable. The audit used repository source, existing log and database evidence, synthetic accounts and disposable replay databases.
