# Check overnight handoffs across rotation changes

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Changing an employee's rotation anchor, editing a cycle's length, and reactivating an inactive pattern could each introduce an overlap between ordinary shifts. Replacing a rotation or reactivating an assignment can have the same effect.

The write transaction now compares the effective roster before and after these changes, including weekly fallback shifts, overrides, existing cover, and approved swaps. It resolves a sample of each affected period around exceptions and dates of coverage. When the old and proposed schedules have different periods, comparisons between their recurring phases find conflicts that occur later without resolving dates through the full combined repeat. Bounded changes stop at the applicable end date. The check permits exact handoffs and changes that remove or reduce existing overlaps.

The roster screen puts keyboard focus on rejected rotation changes and keeps the draft available for correction. The cycle editor explains the effect of shortening a cycle on steps beyond the new last day.

## Files changed

| Area | Files |
| --- | --- |
| Rotation and roster checks | `OrdinaryRosterDates.php`, `ShiftRosterService.php` |
| Rotation workspace | `ShiftRotationsTab.tsx` |
| Regression coverage | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- A new API regression reproduced an overlap after changing the anchor. It covers cycle and anchor edits, assignment replacement, reactivation, version rollback, a conflict beyond the first repeat of either schedule, and a successful bounded edit and a successful reduction of existing overlaps.
- A disposable comparison matched an exhaustive scan of 200 repeating schedule cases, including finite coverage and long cycles.
- The HR, Payroll, Finance, tenant isolation, and migration suite passed 210 tests with 7,583 assertions on SQLite and disposable MariaDB. The HR and Payroll frontend suite passed 86 tests.
- Chrome verified cycle, anchor, and activation conflicts, keyboard focus, draft preservation, and successful retry of corrected edits. The rotation workspace and dialogs passed axe WCAG A and AA checks and had no horizontal overflow at 320px and 1440px.
- TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
