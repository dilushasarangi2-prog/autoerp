# Protect attendance when changing roster settings

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Editing an assigned shift template changed its end time on a finalized date. Adding a holiday could replace a closed working day, and editing a rotation step could turn a closed shift into a rest day.

Shift hours, attendance rules, breaks, holiday calendars, and rotation changes now use the roster attendance reconciliation. Writes preserve finalized schedules and manual attendance corrections. When a change affects existing open attendance, the same transaction recalculates that attendance using its recorded punches and leave. Holiday premium snapshots remain linked to the recorded work. Cosmetic changes such as renaming a template or a break can proceed when the underlying rules stay the same.

Shared templates compare effective break rules using the attendance record's workspace. The roster also checks both dates when a holiday moves and preserves finalized dates when shortening future rotation coverage. The break editor focuses a rejected write's error and keeps the draft.

## Files changed

| Area | Files |
| --- | --- |
| Settings and reconciliation | `ShiftRosterService.php`, `AttendancePeriodService.php`, `HrShiftBreak.php` |
| API | `HrShiftController.php`, `HrHolidayController.php` |
| Interface and regression coverage | `ShiftsAndBreaksTab.tsx`, `RosterSchedulerPage.test.tsx`, `ShiftManagementPhase1ATest.php` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- Three focused SQLite API regressions passed with 70 assertions. They cover finalized dates without attendance rows, branch-specific break changes, metadata edits, holiday insertion and relocation, and protected rotation edits and future shortening.
- The scoped SQLite and disposable MariaDB suites each passed 307 tests with 9,308 assertions. The HR and Payroll frontend suites passed 91 tests across 12 files.
- Chrome verified protected shift templates, breaks, holiday additions, and rotation settings at 320px and 1440px. The forms focused the error and preserved the draft. Axe WCAG A and AA checks passed without document overflow.
- TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
