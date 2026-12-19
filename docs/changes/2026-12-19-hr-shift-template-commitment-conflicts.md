# Protect overnight commitments when shift template hours change

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Editing a shift template could introduce an overnight conflict after cover was approved. The template could supply the hours of the cover itself or of an adjacent assignment or rotation. Historical approved swaps without saved hours can also read template hours.

Timing edits now compare affected employees' effective roster before and after the change. An overlap with cover or an approved swap rolls back the edit and leaves its original version available for correction. Edits that preserve the hours skip the schedule comparison. New direct assignments, cover, and rotation scheduling reads lock the relevant shift templates so they can validate against the committed hours. Approved swaps with recorded hours still use those hours.

The shift template list uses responsive cards on narrow screens and the shared table on wider screens. A rejected edit focuses the error, shows the affected dates, and retains the entered hours. New shift templates return their initial edit version.

## Files changed

| Area | Files |
| --- | --- |
| Template and roster validation | `HrShift.php`, `ShiftRosterService.php`, `HrShiftController.php` |
| Shift template screen | `ShiftsAndBreaksTab.tsx` |
| Regression coverage | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The API regression reproduced the shift template overlap before the fix. Regression coverage includes changes to both sides of the cover handoff, shifts reached through a rotation, and a successful template edit after a rejected change.
- The combined SQLite and disposable MariaDB suites each passed 201 tests with 7,388 assertions. The suites include shift template edits, direct assignments, rotations, swaps, and optimistic version checks.
- Chrome rejected a one-second template overlap, focused the error and retained the entered hours, then saved a corrected time. Axe and horizontal-overflow checks passed at 320px and 1440px. The rotation follow-up rehearsal passed at the same widths and verified correcting rejected assignments and pattern edits, an exact handoff, and deactivation.
- The focused frontend suite passed 101 tests. The 12 roster frontend tests passed again after the error-focus change. TypeScript, scoped ESLint and Pint, the production build, Markdown lint for the three changed documents, and `git diff --check` passed.
