# Payroll setup review before approval and posting

A calculated payroll run could pass approval with stale salary components, contribution amounts, or withholding. In disposable rehearsals, an allowance changed a fresh gross amount from 3,500.00 to 3,650.00. New contribution and withholding settings separately changed a fresh calculation from 0.00 to 700.00. The older calculation could still be approved in each case.

| Files | Change |
| --- | --- |
| `PayrollCalculationEngine.php`, `PayrollStatutoryService.php`, and `PayrollTaxService.php` | Reuse the calculation rules to verify saved salary component lines, employee and employer contributions, and withholding. Review loads the calculations' applicable rules once per workspace and uses the saved amounts for the run's other inputs. |
| `PayRunExecutionService.php` and `PayrollPayslipItem.php` | Run the setup check after verifying employee coverage, salary inputs, attendance, and leave. Use established item codes when reading the saved attendance deductions for withholding review. |
| `PayrollComponentController.php` and `PayrollStatutoryRuleController.php` | Serialize component and contribution changes with payroll review using the same tenant lock already used by salary structure and tax table changes. |
| `PayrollEngineTest.php` | Reproduce the stale calculations and verify rejection, recalculation, reversal, replacement, historical amounts, and query counts for a workspace with more than one employee. |
| `PayRunManagementPage.tsx`, `PayRunManagementPage.test.tsx`, `docs/hr-user-guide.md`, and `docs/notes/2026-12-07-hr-end-to-end-audit.md` | Show the affected setting, employee, and recovery action and record the scope of verification. |

The check applies to standard payroll and linked replacements. Off-cycle assessments continue to use the explicitly reviewed amounts. Posting still uses only the adjustments and loan repayments included in the approved calculation. The change requires no schema migration.

## Verification

- The full SQLite suite passed 1,797 tests with 19,815 assertions under UTC. The Colombo SQLite HR, payroll, Finance, and architecture profile passed 235 tests with 6,096 assertions. All 65 focused frontend tests passed. Project-wide TypeScript, focused ESLint and Pint, the production frontend build, and `git diff --check` passed.
- The fresh MariaDB 10.4.32 Payroll profile passed 31 tests with 666 assertions. A two-connection rehearsal held a rule created through the actual contribution controller uncommitted. The database showed approval waiting on the tenant lock. After commit, approval rejected the stale contributions and kept the draft status, version, and original amounts.
- Chrome changed a salary structure and withholding table through payroll setup and verified that approval rejected each stale calculation. It then created a contribution rule and verified that posting rejected the stale approval. The replacement posted 526.50 net pay through Finance with 682.50 in both journal debits and credits. The reversed payslip kept its original withholding. Four states at 320 or 1440 CSS pixels had zero axe violations and no horizontal overflow.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
