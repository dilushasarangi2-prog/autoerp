# Payroll employee coverage before approval and posting

A new salary assignment could add an employee to an already calculated period while the existing pay run still passed approval. A transfer out of the paying workspace could similarly leave an ineligible employee in a run awaiting posting.

| Files | Change |
| --- | --- |
| `PayRunExecutionService.php` | Reuses the calculation scope to review both included and missing employees. The review locks the tenant and the relevant employees before reading current inputs. Historical replacements keep the reversed run's employee scope. |
| `PayrollAssignmentController.php` | Serializes assignment writes with payroll's candidate check. This lets review see assignments that finish before it acquires the tenant lock. |
| `PayRunManagementPage.tsx` and `PayRunManagementPage.test.tsx` | Display the employee and the action available at the current run status. |
| `PayrollEngineTest.php`, `docs/hr-user-guide.md`, and `docs/notes/2026-12-07-hr-end-to-end-audit.md` | Cover and document recalculation, transfer after approval, and reversal followed by a fresh standard run. |

## Verification

- The Colombo SQLite HR, payroll, Finance, and architecture profile passed 229 tests with 5,965 assertions. The fresh MariaDB 10.4.32 HR, payroll, and Finance profile passed 219 tests with 5,918 assertions.
- Two independent MariaDB connections exercised the salary assignment controller and pay run approval. The database showed payroll waiting on the tenant row while the assignment was uncommitted. After commit, payroll rejected the omission and kept the draft status, version, and gross pay.
- All 63 focused frontend tests, project-wide TypeScript, focused ESLint and Pint, the production frontend build, and `git diff --check` passed.
- Chrome exercised salary assignment creation, blocked approval, recalculation, approval, blocked posting after another assignment, reversal, and a fresh standard run posted through Finance. At 320 and 1440 CSS pixels the three checked states had zero axe violations and no horizontal overflow. The posted journal balanced at 7,000.00 for three employees. The reversed run kept its two payslips and had no journal.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
