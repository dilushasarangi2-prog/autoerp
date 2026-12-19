# Protect overnight handoffs when holiday calendars change

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Moving a holiday could reveal an overnight overlap between two shifts that had been valid with the holiday in place. Deleting a holiday or changing calendar selection can bring the same underlying shift back into effect. A new workspace calendar can supersede the tenant calendar even when the new calendar has no dates.

The affected employees' effective rosters are compared within the calendar write transaction. A new or extended overlap rolls back the change. The comparison includes ordinary assignments, dated cover, and approved swaps. The resolver selects calendars in a stable order when more than one calendar has the same priority. Changing a calendar name or other holiday details can proceed without changing the effective dates.

The holiday calendar screen now uses the shared roster cards and tables, labelled form controls, keyboard focus on conflict details, and a jump to the selected calendar's dates. Calendar switches cancel earlier requests. The holiday date is constrained to its calendar year and the overtime multiplier accepts hundredths, matching persisted values.

## Files changed

| Area | Files |
| --- | --- |
| Holiday and roster validation | `HrHolidayController.php`, `ShiftRosterService.php` |
| Calendar workspace | `HolidayCalendarsTab.tsx` |
| Regression coverage | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- An API regression reproduced the overlapping roster before the fix. It covers holiday date edits and deletion, calendar deletion, default removal and replacement, workspace calendars, rollback of record versions, metadata edits, and successful changes after removing the conflicting shift.
- The HR, Payroll, Finance, tenant isolation, and migration suite passed 209 tests with 7,539 assertions on both SQLite and disposable MariaDB.
- All 85 HR and Payroll frontend tests passed. The roster regressions cover keyboard focus and draft recovery after an error, discarding the response from a previously selected calendar, and using the selected year's date limits.
- Chrome verified navigation to the holiday list, the date default for the selected year, rejection of a conflicting date change and deletion, and correction without losing the draft. The calendar tab and error dialog passed axe WCAG A and AA checks and had no horizontal overflow at 320px and 1440px.
- TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
