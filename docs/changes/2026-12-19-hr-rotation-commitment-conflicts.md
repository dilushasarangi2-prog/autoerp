# Protect overnight cover and swaps from rotation changes

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

An active rotation could introduce a 05:00 shift after an employee was already assigned overnight cover through 06:00. Later changes to the rotation or its assignment could cause the same overlap or expose a conflicting fallback schedule.

Rotation assignment creation, edits, deactivation, cycle changes, activation, and step changes now compare effective shifts before and after the write. A new or extended overlap with existing cover or an approved swap rolls back the change and preserves the saved versions and steps. Exact handoffs remain available. Parent rotations and affected employees are locked during the comparison. Commitment dates and effective roster reads are gathered in employee batches for pattern-wide changes.

Rotation patterns, steps, and assignments use responsive tables and cards. Assignment controls use the roster participant search. List requests are cancelled when superseded, and a completed step request cannot reopen a dismissed dialog. New rotations and assignments return their initial edit version.

## Files changed

| Area | Files |
| --- | --- |
| Rotation writes and roster comparison | `ShiftRosterService.php`, `HrShiftController.php` |
| Rotation screen | `ShiftRotationsTab.tsx` |
| Regression coverage | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The rotation API regression reproduced the overlap before the fix. The focused engine and roster API tests passed 34 tests with 575 assertions after the fix. They cover rotation assignment creation and edits, step creation and removal, pattern activation and deactivation, cycle shrink, accepted handoffs, and rollback when a fallback shift would overlap existing cover.
- The focused roster frontend suite passed 12 tests, including dismissal while a rotation step request is pending.
- The combined SQLite suite passed 200 tests and 7,369 assertions. The production build passed on retry. Windows memory pressure interrupted the MariaDB run, and browser rehearsal for this rotation change is pending.
