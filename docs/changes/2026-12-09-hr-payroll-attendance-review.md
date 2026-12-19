# Payroll review of attendance and approved leave

Regular payroll could approve a calculation after HR corrected attendance and post an approved run after unpaid leave changed. Moving an hour of work between holiday rates demonstrated that total overtime hours alone could miss a pay change.

| Files | Change |
| --- | --- |
| `PayRunExecutionService.php` | Payroll checks each employee's saved attendance, unpaid leave, ordinary overtime, and holiday overtime at each rate before approval and posting. Review locks the employee rows before reading HR inputs so a correction already in progress is visible once it commits. Posting holds the locks through the payroll and Finance transaction. |
| `PayrollAttendanceIntegrationService.php`, `PayrollCalculationEngine.php`, and `PayrollPayslipItem.php` | Reuse the same aggregation, workspace and employment-date filters, and overtime item codes in calculation and review. The payroll review loads attendance and approved leave for the run together. |
| `PayRunManagementPage.tsx` and `PayRunManagementPage.test.tsx` | Show the employee and the recovery action when payroll rejects a stale run. Drafts can be recalculated. An approved run can be reversed and replaced. |
| `PayrollEngineTest.php`, `docs/hr-user-guide.md`, and `docs/notes/2026-12-07-hr-end-to-end-audit.md` | Cover equal-hour premium corrections, unpaid leave on the period's last day, the legacy calendar workspace, and the final replacement journal. |

The change uses existing payslip totals and overtime lines and requires no migration. The reversed payslip preserves its approved amounts and attendance values. The replacement records the corrected payroll and its own journal.

## Verification

- The complete SQLite suite passed 1,792 tests with 19,749 assertions under UTC, the timezone expected by the configuration tests. The focused Colombo SQLite profile passed 227 tests with 5,951 assertions, and the MariaDB HR, payroll, and Finance profile passed 217 tests with 5,904 assertions. A focused SQLite rerun included the legacy workspace regression and passed both attendance tests with 18 assertions.
- In a separate MariaDB rehearsal, an HR process took the employee lock and held an attendance correction uncommitted. The database showed payroll waiting on that row. Once HR committed, the payroll process rejected the stale draft and kept its status and version.
- The complete frontend suite passed 876 tests in 192 files. Project-wide TypeScript, focused ESLint and Pint, the production frontend build, and `git diff --check` passed.
- Chrome verified blocked approval after an overtime correction, successful recalculation and approval, actual leave approval in HR, blocked posting, and successful reversal and replacement through Finance. Three states at 320 or 1440 CSS pixels had zero axe violations and no horizontal overflow. The saved replacement journal balanced at 3,530.00 and the original reversed payslip retained its recorded values.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
