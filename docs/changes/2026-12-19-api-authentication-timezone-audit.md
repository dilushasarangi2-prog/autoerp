# API authentication timezone audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

The local platform tenant list and currency lookup returned 401 immediately after a successful login. The audit correlated the notices with the live MariaDB login and token timestamps, traced the route guards and client refresh flow, and reproduced the result using disposable accounts and databases.

Laravel read UTC token expiries in the configured `Asia/Colombo` timezone. The five-hour, thirty-minute difference made the one-hour access tokens fail immediately. Refresh rotated the original token, then rejected its replacement and cleared the cookie. An explicit UTC storage and hydration policy for Auth models is the recommended correction. [Audit and recovery options](../notes/2026-12-19-api-authentication-rejection-audit.md)

## Files

| File | Change |
| --- | --- |
| [Authentication rejection audit](../notes/2026-12-19-api-authentication-rejection-audit.md) | Records incident evidence, API and dependency review, verification results, and the recommended fix. |
| This change record | Records the audit scope and checks. |

## Verification

| Check | Result |
| --- | --- |
| Local `auth:incident` and `auth:readiness` | Both notices matched. All 17 readiness checks passed. |
| Isolated HTTP replay on SQLite 3.39.2 and MariaDB 10.4.32 | Both incident routes and refresh returned 401 under Colombo. Login, refresh, and both routes returned 200 under UTC. |
| UTC access-token expiry boundary on SQLite | The token worked one second before expiry and was rejected at expiry. Refresh and both retried requests succeeded. |
| `AuthLoginFlowTest` under Colombo and UTC | Tenant and platform profile requests returned 401 under Colombo. UTC passed both tests with 25 assertions. |
| SQLite Auth feature and unit suites under UTC | 25 tests and 238 assertions passed. |
| Full backend suite on SQLite under UTC | 1,725 tests and 18,416 assertions passed. |
| SQLite focused contract and migration checks under UTC | 11 tests and 129 assertions passed. |
| Workspace timezone and rental calendar tests under UTC | Nine tests and 33 assertions passed. |
| Vitest for API, Auth, and Tenant | 75 tests passed across 19 files. |
| Full Vitest suite | 844 tests passed across 189 files. |
| Type check, frontend lint, and production build | Passed. TypeScript needed a 2,304 MiB Node heap on this host. The build used an ignored directory. |
| PHP style | Full Pint flagged only the temporary audit probe. The probe was retired as an ignored text file, and the changed-file check passed. |
| Dependency audits | Composer platform requirements passed. The advisory checks reported 43 Composer advisories and two npm advisories. |
| Markdown lint | No findings in the two audit files. The configured repository-wide run reported 3,705 existing issues. |

The audit replay wrote only to disposable databases. The readiness check used a temporary cache entry.
