# Preserve UTC timestamps in authentication

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>

## Reason

The Auth clock issued one-hour bearer tokens from UTC. The standard Eloquent date cast read the stored clock values in the application timezone, so `Asia/Colombo` made fresh tokens appear expired. The same conversion affected the replacement token and the timestamps used for session activity and refresh grace. [Incident and OAuth audit](../notes/2026-12-19-api-authentication-deep-audit.md)

The Auth cast now reads timestamps using UTC and normalizes writes to the model's database format. It preserves immutable values, nullable fields and JSON serialization. Existing UTC records work with the current schema and application timezone. The MariaDB check used the existing connection timezone, including for the nullable rotation and revocation `TIMESTAMP` fields.

## Affected files

| Files | Change |
| --- | --- |
| [UTC cast](../../app/Modules/Auth/Casts/UtcImmutableDateTime.php) and [Auth models](../../app/Modules/Auth/Models) | Apply the cast to tenant and platform session, access-token and refresh-token timestamps, and to authorization-code timestamps. |
| [Login-flow tests](../../tests/Feature/Auth/AuthLoginFlowTest.php) | Exercise both realms under `Asia/Colombo`, including exact access expiry, refresh, retry and logout. |
| [Model cast tests](../../tests/Unit/Auth/UtcImmutableDateTimeTest.php) | Verify existing UTC storage, offset normalization, immutability, nulls and serialization. |
| [Configuration test](../../tests/Feature/Configuration/ConfigurationManagementCrudTest.php#L454) | Assert the configured application timezone as the workspace fallback. |
| [Auth README](../../app/Modules/Auth/README.md#persistence-rules) | Record the UTC persistence convention. |

## Verification

| Check | Result |
| --- | --- |
| Login regressions before the fix | Both tests returned 401 on the first authenticated request. |
| Auth feature and unit suites on in-memory SQLite | 27 tests and 259 assertions passed in each of the `Asia/Colombo` and UTC profiles. |
| Auth feature and unit suites on disposable MariaDB 10.4.32 | 27 tests and 259 assertions passed with `APP_TIMEZONE=Asia/Colombo`, including the existing rotation and grace-window cases. |
| HTTP replay on both engines with `Asia/Colombo` | Login, platform tenant list, currency lookup, refresh and retries returned 200. The original bearer worked one second before expiry and returned 401 at expiry. |
| Verified tenant hostname on SQLite under `Asia/Colombo` | Login, tenant profile, currency lookup, refresh and the retried profile returned 200. |
| Read-only check on the incident's MariaDB records | Both persisted access expiries hydrate at their original UTC instants under the existing application configuration. |
| Workspace preference regression | One test and nine assertions passed in each timezone after the assertion was corrected. |
| Full SQLite backend suite with `APP_TIMEZONE=UTC` | 1,727 tests and 18,438 assertions passed. Both Auth login regression tests set `Asia/Colombo` explicitly. |
| Initial full SQLite run under `Asia/Colombo` | The run reported one workspace preference assertion, since corrected, and 14 Vehicle Rental calendar cases. Three representative rental cases reproduced with the original Auth model classes from `HEAD`. |
| PHP style, Markdown and whitespace | Pint, focused Markdown lint and `git diff --check` passed. |
