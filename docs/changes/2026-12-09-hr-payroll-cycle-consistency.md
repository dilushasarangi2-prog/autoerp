# Pay cycles in standard payroll and retroactive arrears

A monthly calculation included a weekly employee and used the weekly base salary for the full month. The period form always saved a monthly period. A separate arrears rehearsal compared a paid weekly salary of 500.00 with a later monthly salary of 2,200.00 and proposed 1,700.00 for the previously paid week.

| Files | Change |
| --- | --- |
| `PayRunExecutionService.php` and `PayrollStructureController.php` | Standard calculations and review use the period's pay cycle when selecting the employee roster. An explicitly selected structure must match the period. Historical replacements use the original employee roster and require period-compatible assignments. Structure changes serialize with calculation and review. |
| `PayrollRetroactivePayService.php` | Automatic arrears check the current assignment and each affected historical period against the target cycle. A mismatch identifies the applicable salary assignment or payslip and prevents an adjustment from being queued. |
| `PayRunManagementPage.tsx`, `PayPeriodSelect.tsx`, `SalaryStructuresTab.tsx`, and `payrollTypes.ts` | Payroll periods can be created with any supported pay cycle. Changing the cycle clears the working-days default. The form, period selectors, and run list use matching cycle labels. |
| `PayrollEngineTest.php` and `PayRunManagementPage.test.tsx` | Cover separate monthly and weekly payroll, mismatched structures, posting after an assignment changes cycle, replacement, invalid arrears, and period creation. |
| `docs/hr-user-guide.md` and `docs/notes/2026-12-07-hr-end-to-end-audit.md` | Document the period selection, assignment scope, and arrears recovery path. |

Existing paid records retain their original amounts. Historical pay spanning different cycles requires the original payroll evidence and a reviewed adjustment when a payment is due. The change requires no database migration.

## Verification

- The complete SQLite suite passed 1,795 tests with 19,776 assertions under UTC. The Colombo SQLite HR, payroll, Finance, and architecture profile passed 233 tests with 6,057 assertions. All 64 focused frontend tests passed. Project-wide TypeScript, focused ESLint and Pint, the production frontend build, and `git diff --check` passed.
- The MariaDB 10.4.32 HR, payroll, and Finance profile completed 221 cases with 5,922 assertions and two setup errors. Both new payroll regressions passed. The two attendance cases stopped while the disposable database ran out of space during schema setup. Both passed in the complete SQLite suite. A further MariaDB rerun lost its test server connection before completing.
- Chrome created a weekly structure, assignment, and calendar period. The overlapping monthly calculation included the three monthly employees and excluded the weekly assignment. The weekly run paid one employee and posted 500.00 in balanced Finance debits and credits. Chrome also verified that the arrears form identified the previously paid weekly payslip, kept its 500.00 amount, and queued no adjustment. Four states at 320 or 1440 CSS pixels had zero axe violations and no horizontal overflow.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
