# Protect finalized cover and flag changes in staff availability

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Removing cover after attendance closed changed the historical roster and deleted the arrangement. The roster service now checks closed periods and finalized participant records before creating, editing, or removing cover. Edits check both the saved and proposed attendance dates. The check retains the saved workspace when an employee transfers and uses the same transaction lock as attendance finalization. The cover list and details API identify finalized arrangements, and the screen shows their read-only status.

Recording employee unavailability after scheduling also left both cover and incoming swaps without a staffing warning. The roster checks effective cover hours and frozen incoming swap hours against daily availability overrides and timed blocks in the arrangement's workspace timezone. The latest daily entry applies, and availability is required through the scheduled end. Elapsed arrangements keep their historical schedules without retroactive warnings from current availability. Staffing responses identify the affected role while keeping reasons and source records private.

## Files changed

| Area | Files |
| --- | --- |
| Attendance protection | `AttendancePeriodService.php`, `HrAttendancePeriodClosure.php`, `ShiftRosterService.php` |
| Availability | `RosterEmployeeAvailability.php`, `RosterStaffingIssues.php`, `HrEmployee.php`, `HrEmployeeAvailability.php`, `ShiftHoursData.php` |
| API and UI | `HrShiftController.php`, `ShiftReallocationsTab.tsx`, `hrTypes.ts` |
| Regression coverage | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- Focused SQLite regressions cover closed and finalized attendance, moving between dates and workspaces, unrelated closures, historical roster retention, daily and timed availability, overnight hours, the exact end of a shift, and keeping reasons private.
- The scoped SQLite and disposable MariaDB runs each passed 301 tests with 9,173 assertions. The HR and Payroll frontend suite passed 90 tests across 12 files.
- Chrome verified staffing warnings, read-only finalized cover, and replacement of open cover at 320px and 1440px. The roster, cover, and swap screens passed axe WCAG A and AA checks without document overflow.
- TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
