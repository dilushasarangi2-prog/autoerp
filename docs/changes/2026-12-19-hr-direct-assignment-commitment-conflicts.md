# Protect cover and swaps from later direct assignment changes

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

The system accepted a 05:00 direct shift on the date when already saved overnight cover ended at 06:00. Editing or moving a shift could do the same. Cancelling a specific-date override could also reveal a conflicting recurring assignment.

Direct assignment creation, updates, and cancellation now compare the effective roster around the affected cover and approved swap dates. Changes that introduce or extend an overlap roll back with a message identifying the affected dates. Exact handoffs and edits that reduce a legacy overlap remain possible. Employee locks serialize the comparison and assignment write with other direct assignment, cover, and swap writes. The check uses the dates of actual commitments, including for open-ended weekly assignments.

The assignment screen uses the roster participant search, responsive cards on phones, and consistent pagination. Filter changes cancel superseded requests. Conflict feedback stays in the save or cancellation dialog so the manager can review the entered values.

## Files changed

| Area | Files |
| --- | --- |
| Assignment validation and roster lookup | `ShiftRosterService.php`, `HrShiftController.php` |
| Assignment and roster screens | `ShiftAssignmentsTab.tsx`, `RosterGridTab.tsx` |
| Regression coverage | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The direct assignment regression reproduced the overlap before the fix. The focused engine and roster API tests passed 27 tests with 513 assertions. They cover specific dates, date ranges, weekly schedules, updates, employee changes, fallback exposure on cancellation, approved swaps, exact handoffs, and partial repair of a legacy overlap.
- Chrome verified a refused overlap, correction in the same form, an accepted exact handoff, and a blocked cancellation that would have exposed a conflicting weekly shift. It verified the cancellation after the conflicting fallback was removed. Visual inspection, axe WCAG A and AA checks, and horizontal-overflow checks passed at 320px and 1440px.
- SQLite and disposable MariaDB passed 193 tests and 7,307 assertions each across HR, Payroll, Finance, roster APIs, employee tax identity, tenant isolation, and migration integrity. The focused frontend suite passed 100 tests. TypeScript, scoped ESLint and Pint, Markdown lint for the three changed documents, the production build, and `git diff --check` passed.
