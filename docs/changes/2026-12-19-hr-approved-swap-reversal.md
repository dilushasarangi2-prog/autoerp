# Restore future shifts after an approved swap changes

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

An approved swap could still govern a future schedule after employment changed. Shift managers could withdraw pending requests, but the accepted exchange had no corresponding correction.

Managers can now record a reversal with a reason and the expected swap version. AutoERP retains the approved record and agreed hours, and stores a linked reversal with the actor, time, and the sides restored. It restores only shifts after the workspace's current date and protects existing attendance evidence. Each proposed restoration must fit the adjacent effective shifts. A failed handoff check rolls back the reversal and version change.

The roster, staffing warnings, and checks for duplicate swaps and cover use the restored schedule. The swap list shows the original approval, the side or sides restored, and the reversal reason.

## Files changed

| Area | Files |
| --- | --- |
| Append-only storage | `2026_12_19_170001_create_hr_shift_swap_reversals_table.php`, `HrShiftSwapReversal.php`, `HrShiftSwap.php` |
| Roster and API | `ShiftRosterService.php`, `RosterStaffingIssues.php`, `HrShiftController.php`, HR `Routes/api.php` |
| Swap workspace | `ShiftSwapsTab.tsx`, `hrApi.ts`, `hrTypes.ts` |
| Regression coverage | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Deployment

Apply the new creation migration before serving the updated application. It adds the reversal table alongside the existing swaps and schedules. A rollback drops the reversal history and makes the original approvals effective again, so retain the reversal records and confirm the effective roster before rolling back an installation with recorded reversals.

## Verification

- The API tests cover manager access, stale versions, overlap rollback, preservation of approval and agreed hours, replacement scheduling, and restoration when the other side has elapsed or has finalized attendance.
- The frontend regression verifies conflict focus, preserving the reason, and displaying the retained approval after successful reversal.
- The scoped SQLite and disposable MariaDB suites each passed 220 tests with 8,118 assertions. The HR and Payroll frontend suite passed 89 tests in 12 files. TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
- Chrome verified reversal, the restored roster, and the retained approval at 320px and 1440px. The form and swap list passed axe WCAG A and AA checks without document overflow.
- A disposable SQLite database with a recorded reversal preserved the original approval and frozen hours through rollback and reapply. Dropping the table removed the reversal record as expected.
