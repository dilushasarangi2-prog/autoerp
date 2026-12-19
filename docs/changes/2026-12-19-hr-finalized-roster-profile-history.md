# Preserve finalized rosters across employee profile changes

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Changing a last employment day could remove an already finalized shift from the roster. A workspace transfer could replace an earlier finalized working day with a holiday from the destination workspace, and the original workspace could lose access to the day.

The employee write now records affected finalized days before changing employment dates, status, department, or workspace. The record retains the effective shift, hours, timezone, holiday facts, and original workspace and department. The first retained record for an employee and date is immutable. The attendance finalization lock, employee version check, and tenant constraints govern the write.

Single-day and batch roster reads both use retained days. The roster filters historical days by their recorded workspace and department and omits current cells that belong outside the selected scope. Existing open attendance recalculates when the revised profile changes its schedule. Finalized attendance and approved manual corrections retain their recorded values. Attendance punch attribution interprets a prior overnight shift using its original timezone so a clock-in in a different workspace stays on the correct open day.

The grid uses the selected date range for its columns. A transferred employee with one retained day can appear above employees with a full schedule without hiding their other dates. Dates outside the displayed employee's workspace stay blank. The employee is omitted when every date in the selected range belongs to a different workspace or department. Apply an optional employee name or number filter to find current and historical rows in the selected workspace and dates. The date controls stack on the narrowest screens to preserve their touch targets, and the date columns keep room for shift labels.

## Files changed

| Area | Change |
| --- | --- |
| Employee writes and attendance | Preserve finalized days in the profile transaction, protect them through future attendance writes, and reconcile open attendance. |
| HR schema and models | Add a tenant-scoped immutable finalized roster model and its forward migration. |
| Roster API and grid | Apply historical workspace and department filters, search employees by name or number, label retained finalized shifts, and render the selected date columns. |
| Regression tests | Cover transfer, employment end, attendance protection, snapshot immutability, and mixed historical and current rows. |

## Deployment and existing history

Apply the new creation migration before serving this version. It adds the retained roster table alongside existing attendance and employee records. It captures the schedule available before a supported profile edit, including dates finalized before the migration. Earlier schedules already rewritten by an old profile change cannot be reconstructed from this table.

Rolling back the migration drops the retained days. Preserve the table and assess reporting impact before rolling back an installation with retained history.

## Verification

- SQLite and MariaDB each passed 309 tests and 9,363 assertions across HR features, HR and Finance modules, migration baseline, tenant isolation, historical retention, and Payroll. These include the Colombo-to-Los Angeles clock-in regression.
- All 93 HR and Payroll frontend tests passed across 12 files. TypeScript, scoped ESLint, and the production build passed.
- Chrome saved the revised employment date, filtered by employee number and name, and displayed the retained shift and changed open day at 320 and 1,440 CSS pixels. The roster had no document overflow or axe WCAG A or AA violations at either width.
- The browser sweep checked 44 route states and 45 section navigation states across HR and Payroll. The route and navigation checks reported no document overflow or axe WCAG A or AA violations after the phone date controls were adjusted.
- Rolling back and reapplying the migration on a disposable database removed only the retained roster table and left employee and period closure evidence unchanged.
- The latest SQLite roster, leave, and employee deletion regressions passed 60 tests and 1,212 assertions. The focused MariaDB follow-up passed 29 tests and 398 assertions.
