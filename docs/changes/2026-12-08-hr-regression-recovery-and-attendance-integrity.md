# HR regression recovery and attendance integrity

## Context

The tree at `156cc76fc` matched `92bb994b4` byte for byte. It had dropped the HR and payroll remediation already present in its parent `bad69bbcc`, whose tree matched `d728e0fe1`. This pass restored the 171 affected paths, including their tests and all previously published change records. The exact recovery is the tree diff from `156cc76fc` to `d728e0fe1`. The six restored migration files were applied unchanged in the upgrade rehearsal.

The restored work covers employee accounts and documents, attendance review, leave evidence and cancellation, roster break visibility, device mappings, salary setup, pay runs, adjustments, loan deductions, retroactive pay, and payslip search and printing. The recovered [HR follow-up record](2026-12-07-hr-follow-up-integrity-and-usability.md) and [technical audit notes](../notes/2026-12-07-hr-end-to-end-audit.md) retain the earlier workflow evidence and verification gaps.

## Findings and fixes

| Status | Finding and change | Affected files |
| --- | --- | --- |
| Resolved | An incorrect-time correction could remove several valid work sessions. The attendance engine now supersedes only the amended first clock-in or last clock-out. It rejects a correction that crosses a retained punch. The original punch and adjustment history stay linked to the record. | `AttendanceCalculationEngine.php`, `AttendancePhase3Test.php` |
| Resolved | Future punches could affect attendance totals. The engine requires an observed instant. Import previews compare each civil time against the employee's workspace timezone and reject nonexistent local times. Import commits use that same wall time. | `AttendanceCalculationEngine.php`, `BatchAttendanceImportService.php`, `AttendancePhase3Test.php` |
| Resolved | A QR issued for another workspace could record attendance in the current workspace. The capture adapter now uses the scoped employee and kiosk, retaining support for shared kiosks. | `TotpQrCaptureAdapter.php`, `AttendancePhase3Test.php` |
| Resolved | Manual biometric capture against a shared device could reach another workspace's mapping. A retry using an equivalent timestamp offset could also return 404 after deduplication. Ingestion checks the workspace under lock and resolves the saved punch using the same stamp identity as deduplication. | `BiometricCaptureAdapter.php`, `BiometricLogIngestionService.php`, `AttendancePhase3Test.php` |
| Resolved | Concurrent employee creation could allocate the same automatic employee number. Number allocation and code validation now read the current tenant data under the tenant write lock. Employee creation and initial status history commit together. | `EmployeeCreationService.php`, `EmployeeNumberService.php`, `EmployeeUpdateService.php`, `EmployeeValidationService.php` |
| Resolved | A dated unavailability entry could exclude an employee from service lookups on unrelated days. Service lookups now use the latest entry for the requested workspace day and compare timed entries as absolute instants. | `HrEmployee.php`, `EmployeeQueryService.php`, `EmployeeLookupService.php`, `AttendancePhase3Test.php` |
| Resolved | SQL date columns were encoded as UTC timestamps. A timestamp could carry the previous day in a positive-offset server timezone. HR and payroll send civil dates as `YYYY-MM-DD`. Punch and audit instants keep their timestamp format. | HR and payroll model date casts, `LeaveManagementPhase2Test.php` |
| Resolved | Tenant and platform sign-in wrote token expiry in UTC but read it in the application timezone. The Auth models for sessions, tokens, and authorization codes now read and write their UTC timestamp fields explicitly. | `UtcTimestamp.php`, Auth access-token, refresh-token, session and authorization-code models, `AuthLoginFlowTest.php` |
| Resolved | The anomaly correction dialog required manually formatted timestamps. It now uses labeled time and date controls, supports overnight corrections, and handles a stale record or a save in progress. | `AttendanceManagementPage.tsx`, `AttendanceManagementPage.test.tsx`, [HR user guide](../hr-user-guide.md) |
| Resolved | Roster filters and modal fields had disconnected labels. The roster grid could not be scrolled by keyboard. Some schedule and leave labels failed text contrast, and lookup clear buttons were too small. Shared controls now supply accessible names, the schedule is keyboard-scrollable, type colors appear beside readable text, and clear buttons meet the 24 CSS pixel target minimum. | `RosterGridTab.tsx`, roster assignment, swap, reallocation, calendar, rotation, and break tabs, `LeaveRequestsTab.tsx`, `GenericLookupSelect.tsx` |
| Resolved | Saving a recurring assignment from the roster erased its effective dates. Both roster entry points support optional bounds, and editing and listing a recurring assignment retain its date range. | `RosterGridTab.tsx`, `ShiftAssignmentsTab.tsx`, `RosterSchedulerPage.test.tsx`, [HR user guide](../hr-user-guide.md) |

HR and payroll civil-date fields now return date-only strings. The current frontend accepts those values as well as the earlier timestamp shape. Any API consumer that requires a time component on a civil-date field should treat that field as a calendar date.

## Verification

- `php artisan test --compact` under `APP_TIMEZONE=UTC` passed 1,744 tests with 19,008 assertions. `npm test -- --maxWorkers=2` passed 860 tests in 192 files. TypeScript, ESLint, and the production Vite build passed.
- The focused SQLite Auth, HR, and payroll suite under `APP_TIMEZONE=Asia/Colombo` passed 124 tests with 2,070 assertions before the service availability fix. Login tests exercised UTC, Colombo, and New York. The final MariaDB profile under the same setting passed 138 Auth, HR, payroll, and migration guard tests with 2,296 assertions.
- The service availability regression and the existing employee creation and lookup test passed on SQLite and MariaDB with 19 assertions per engine.
- Two concurrent MariaDB connections reproduced the automatic-number collision. After remediation both employee creations succeeded with different numbers, with one initial status record each.
- Disposable SQLite and MariaDB upgrades applied, rolled back, and reapplied all six restored migrations. A finalized attendance record, an approved leave request, and a paid payslip retained identical stored values and versions on both engines. The first MariaDB rehearsal ran out of space. The retry passed after removing the disposable test databases.
- Chrome exercised 20 HR and payroll routes or master-data views at 320 CSS pixels and checked 33 employee, leave, attendance, roster, and payroll tabs. It saved a real attendance correction, verified the 540 recorded minutes, checked keyboard tab navigation, and opened a payslip in print mode. Under a Colombo server timezone, it decoded the displayed kiosk QR, signed in, and recorded a punch. Attendance was also inspected at 1,440 CSS pixels.
- An axe-core pass examined 54 rendered route and tab states. The final focused pass found no violations across 16 affected states, including the populated roster and the assignment, swap, and reallocation dialogs. A keyboard scrolled the roster horizontally at 320 CSS pixels. Saving a recurring assignment through the browser returned its original effective dates.
- `php vendor/bin/pint --test --dirty` and `git diff --check` passed. The unrestricted Pint run reported an ignored local test fixture, and the directory-based run included generated Laravel bootstrap caches.
- `npm audit --audit-level=high --json` and `composer audit --locked` reported zero advisories. Composer validated the manifest.

## References

- Laravel documents custom Eloquent date serialization and pessimistic locking inside transactions. [Date casts](https://laravel.com/docs/12.x/eloquent-mutators#date-casting), [Pessimistic locking](https://laravel.com/docs/12.x/queries#pessimistic-locking).
- Tab keyboard behavior and narrow layouts were checked against W3C guidance. [ARIA tabs pattern](https://www.w3.org/WAI/ARIA/apg/patterns/tabs/), [WCAG 2.2 reflow](https://www.w3.org/WAI/WCAG22/Understanding/reflow.html), [WCAG 2.2 target size](https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum.html).

## Verification gaps

Installed biometric terminals, deployment configuration, and representative production records need separate confirmation. The local verification uses disposable databases, a synthetic workspace, and supported device-response fixtures.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
