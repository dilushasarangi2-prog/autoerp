# Check restored shifts when changing cover

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Changing or removing cover could restore an overnight overlap for the original cover employee or the employee marked absent. Validation only checked the incoming cover assignment before an edit.

The reallocation write now locks all affected employees and checks the original and proposed rosters during the same transaction. The check includes the old and new reallocation dates and their adjacent handoffs. It compares both versions on the same clock when a dated cover assignment gives way to an ordinary scheduled shift. Rejected changes retain the saved cover and its version. An exact handoff or a change that reduces an existing overlap remains possible.

The reallocation screen focuses the conflict details and retains an edit draft. Rotation errors now receive focus when they first appear, closing the timing gap found in the focused roster tests.

## Files changed

| Area | Files |
| --- | --- |
| Reallocation and roster validation | `HrShiftController.php`, `ShiftRosterService.php` |
| Roster controls and error focus | `ShiftReallocationsTab.tsx`, `ShiftRotationsTab.tsx` |
| Regression coverage | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The API regression reproduced an accepted change of cover employee that restored a conflicting overnight shift. It covers both employee roles, moving the reallocation, removing cover, rollback, stale versions, corrected handoffs, and reduction of an existing overlap in an Asia/Colombo workspace.
- Four focused backend tests passed with 103 assertions and all 16 roster frontend tests passed.
- The HR, Payroll, Finance, tenant isolation, and migration suite passed 213 tests with 7,649 assertions on SQLite and disposable MariaDB.
- All 87 HR and Payroll frontend tests passed. Chrome checked rejected edits, draft recovery, focus on edit and removal conflicts, and successful removal after correcting the roster. The cover workspace passed axe WCAG A and AA checks and had no horizontal overflow at 320px and 1440px.
- TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
