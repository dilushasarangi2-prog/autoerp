# HR termination and payroll employment dates

The employee API accepted a termination without a last employment day. Payroll could then include the terminated employee in later periods when an open salary assignment remained. A calculated run also accepted employment date changes between calculation, approval, and payment. Moving an employment boundary across a weekend demonstrated that the working-day total alone cannot detect a change in attendance coverage.

The employee creation, status, and validation services require a last employment day at termination and check the date in the employee's workspace. The status, civil employment date, version, and history entry are saved together. Authorized HR staff can record a missing date on an older terminated profile with a version check and a new history entry. A terminated employee is unavailable for work. The profile displays the last day, and the employee list, profile, and Availability tab display the controls supported for a terminated employee.

Standard payroll requires the date when a terminated employee with a salary assignment could be included. The calculation engine records the effective employment start and end with each new standard or correction payslip. Approval and payment check the recorded interval and eligible day count while holding a shared lock on the employee records. Payroll displays the relevant employee and the available recovery step. Draft recalculation replaces its date records and preserves the earlier draft if recalculation fails. Reversal retains approved source records.

The new payroll migration creates a separate tenant-scoped source table with a unique payslip link and a same-tenant foreign key. Deploy the migration with the application change. Earlier standard payslips use the stored eligible-day check because the original effective dates were never recorded. Review a legacy run against its underlying employment and attendance records when a changed boundary may have left the eligible-day count unchanged. The migration leaves historical salary, journals, and payslip values intact. Reverting the migration drops the newly recorded source dates, so retain a backup if a rollback is required after live payroll has been calculated.

## Verification

- Before remediation, the regressions reproduced HTTP 201 for a terminated employee without a date, a payroll calculation that included an employee with a missing date, and a same-working-day-count change that reached journal posting.
- The final SQLite HR, payroll, tenant isolation, migration baseline, and historical retention suite passed 140 tests with 2,287 assertions. Tests cover atomic HR repair, invalid dates and versions, draft rollback, recalculation, the weekend boundary change before payment, exclusion from later periods, and retention of reversal evidence.
- The final MariaDB HR and payroll suite passed 130 tests with 2,240 assertions. All 870 frontend tests in 192 files passed. TypeScript, focused ESLint, Pint, and `git diff --check` passed.
- The additive migration was applied to a copied SQLite installation. Rollback and reapply preserved recorded run, payslip, and line-item values.
- Chrome verified status termination, the read-only availability history for a terminated employee, blocked payroll with actionable guidance, audited repair of a legacy date, and successful recalculation. Its five states at 320 or 1440 CSS pixels had zero axe violations and no page or dialog overflow. The production frontend build passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
