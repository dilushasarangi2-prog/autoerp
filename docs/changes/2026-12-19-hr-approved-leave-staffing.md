# Flag approved leave that affects existing staffing

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Creating cover or approving a swap already checked existing approved leave. In a disposable rehearsal, approving leave after arranging cover left the employee shown as working with no staffing warning.

The roster and the cover and swap lists now mark affected participants as unavailable. The warning includes the portion of an overnight shift on the following date. A shift that ends at midnight has no scheduled time on the following date. The check uses immutable leave days where available and the original approved date range for older records. Roster responses identify the affected role while keeping leave details within the leave workflow.

Leave approval still records the employee's leave. The existing edit, remove, and reversal actions let shift managers review and resolve the staffing impact. Cancelling leave or otherwise resolving the conflict clears the warning.

## Files changed

| Area | Files |
| --- | --- |
| Staffing | `RosterStaffingIssues.php`, `RosterStaffingIssue.php`, `ShiftRosterService.php` |
| Roster interface | `hrTypes.ts`, `StaffingIssueBadges.tsx` |
| Regression coverage | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The focused SQLite API regression passed 39 assertions. It covers pending and approved leave, overnight spillover, the midnight boundary, recorded and legacy leave days, cancellation, and reversal. It also verifies omission of the leave reason from the staffing response.
- The scoped SQLite and disposable MariaDB suites each passed 221 tests with 8,157 assertions. The HR and Payroll frontend suite passed 89 tests in 12 files.
- The additional leave, rate, biometric, and attendance feature suites each passed 78 tests with 958 assertions on SQLite and disposable MariaDB.
- Chrome verified the roster, cover, and swap warnings at 320px and 1440px. A cover replacement cleared the warning. The three screens passed axe WCAG A and AA checks without document overflow.
- TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
