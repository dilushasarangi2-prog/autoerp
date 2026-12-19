# Prevent ordinary overnight shifts from overlapping

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Consecutive ordinary shifts could overlap after midnight. A one-date override could also hide a weekly conflict on its first occurrence, and cancelling the override could reveal that conflict again.

Direct assignment creation, edits, and cancellation now compare the effective roster before and after the write. Shift template timing edits, new rotation assignments, rotation step changes, and deactivation use the same ordinary-shift comparison. The check matches the roster's precedence, including dated assignments and holiday exceptions. It checks the dates around each change in the pattern and a full repeat of each stable weekly or rotation segment. Ordinary shifts are compared on the civil clock. Exact handoffs and repairs that reduce an existing overlap remain possible. Existing cover and approved swaps retain their workspace-time checks.

Assignment and cancellation dialogs focus the error and retain the entered details. The message identifies the affected dates.

## Files changed

| Area | Files |
| --- | --- |
| Roster validation | `OrdinaryRosterDates.php`, `ShiftRosterService.php` |
| Assignment screen | `ShiftAssignmentsTab.tsx` |
| Regression coverage | `ShiftManagementPhase1ATest.php` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The API regression reproduced a saved overlap between two specific-date shifts. It covers date-range boundaries, an exact handoff, later occurrences of an open-ended weekly schedule, cancelling an override, a shift template change, and a nine-day rotation whose conflict first occurs more than two months after its anchor. It also proves a move of an active step is rejected and the original step version survives.
- SQLite and disposable MariaDB each passed 202 tests with 7,417 assertions across HR, Payroll, Finance, tenant isolation, and migration coverage.
- Chrome verified rejected ordinary overlaps, keyboard focus on validation, correction without losing the draft, and cancellation once the conflicting fallback was removed. The assignment dialog and list passed visual inspection, axe WCAG A and AA checks, and horizontal-overflow checks at 320px and 1440px.
- The focused frontend suite passed 101 tests. The TypeScript check, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
