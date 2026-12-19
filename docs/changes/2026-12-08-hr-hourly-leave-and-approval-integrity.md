# HR hourly leave and approval integrity

## Findings and fixes

- Draft payroll treated every half-day attendance record as 0.50 worked days. An employee who worked six hours of an eight-hour shift with 0.25 day of approved unpaid leave was charged an additional 0.25 day of absence. Payroll now uses the recorded worked and scheduled minutes for half-day attendance with fractional approved leave, rounded to the hundredths of a day retained in payroll. The approved fraction remains a separate unpaid-leave deduction, and ordinary half-day attendance retains its existing policy. Affected files include `PayrollAttendanceIntegrationService.php` and `LeaveManagementPhase2Test.php`.
- Approval and cancellation refreshed attendance only for full-day leave. A past scheduled day with fractional leave and no punches could remain absent from payroll totals. Both actions now recalculate the recorded dates, subject to the existing finalized-attendance and manual-review protections. Cancellation releases the original fraction and preserves its day and decision history. Affected files include `LeaveManagementService.php` and `LeaveManagementPhase2Test.php`.
- Pending requests could be approved after their dates fell outside employment or the employee moved to another workspace. Approval now validates the employment dates and workspace with the employee row locked. The original workspace's leave manager can close a transferred employee's pending request and release its reservation. The request remains scoped to that workspace. Affected files include `LeaveManagementService.php`, `HrLeaveController.php`, and `LeaveManagementPhase2Test.php`.
- The request table put review actions beyond the initial view on narrow screens and announced decisions far from the affected row. The responsive layout keeps the dates, status, and actions together, with a wide table on desktop. Errors appear in the affected row. The hourly form explains the day fraction and uses a single date. Affected files include `LeaveRequestsTab.tsx`, `LeaveManagementPage.test.tsx`, and `docs/hr-user-guide.md`.

## Verification

- Before remediation, the approval regression received a successful response after the employee's resignation date was amended. The payroll regression returned 0.50 worked days where the shift records supported 0.75.
- The two focused SQLite regressions passed with 40 assertions. They exercised approval, cancellation, attendance, payroll totals, rounding of a one-third day, original reservations, and denial of cancellation from another workspace.
- The HR and payroll backend suite passed 111 tests and 1,954 assertions on both SQLite and a disposable MariaDB database. The MariaDB run used the Asia/Colombo timezone. `BiometricIntegrationTest.php` now freezes time before provisioning its subscription fixture, so the test checks device diagnostics consistently regardless of the time of day it runs.
- The focused frontend suite passed 47 tests in nine files. It verified duplicate-action prevention and error feedback beside the pending request. Pint on changed files and `git diff --check` passed.
- The serial TypeScript, ESLint, and production build checks passed after Windows exhausted available memory in the parallel run.
- Chrome approved and cancelled an hourly request, retained the cancellation reason, and rendered the employment-date rejection in the affected row. At 320 CSS pixels its actions were visible without horizontal page scrolling. At 1,440 CSS pixels the requests used the wide table. The focused axe-core scan reported zero violations.

## Verification gaps

The tests use synthetic employment, roster, and payroll records. Legacy requests that predate recorded leave days still depend on the available source records for date-level reconciliation. Existing finalized payroll and approved leave history were preserved.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
