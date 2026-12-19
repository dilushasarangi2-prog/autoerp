# Preserve finalized schedules and refresh open attendance

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Approving a pending swap changed a shift on a closed date. Cancelling an ordinary assignment could turn a closed working day into a rest day. Removing cover after leave approval restored a rest day while the open attendance record retained the former shift and 480 scheduled minutes.

Swap requests and approvals now check attendance on both dates under the finalization lock. Managers can still reject a pending request after a date closes. New ordinary assignments, edits, and cancellations compare the effective roster before and after the change, including closed dates without an attendance record. Future changes to recurring assignments can proceed when they preserve protected dates.

Creating or changing assignments and cover, approving swaps, and reversing approved swaps now refresh existing affected open attendance in the roster transaction. Refreshing uses the attendance engine and retains recorded punches and leave evidence. Finalized attendance and approved manual attendance overrides retain their schedules, and roster changes do not create attendance records for dates that had none.

## Files changed

| Area | Files |
| --- | --- |
| Roster and attendance | `AttendancePeriodService.php`, `ShiftRosterService.php` |
| Swap controls | `HrShiftController.php`, `ShiftSwapsTab.tsx`, `hrTypes.ts` |
| Regression coverage | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- Three focused SQLite regressions passed with 65 assertions. They exercise closed dates with no attendance row, rejection after a date closes, recurring assignment changes, approved leave, manual attendance corrections, and the open attendance refresh after cover changes, swap approval, and reversal.
- The scoped SQLite and disposable MariaDB suites each passed 304 tests with 9,238 assertions. The HR and Payroll frontend suites passed 91 tests in 12 files.
- Chrome at 320px and 1440px verified that a finalized swap cannot be approved and can still be rejected. It also verified that a blocked assignment cancellation focuses the error and preserves the reason. These checks passed axe WCAG A and AA and detected no document overflow.
- TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
