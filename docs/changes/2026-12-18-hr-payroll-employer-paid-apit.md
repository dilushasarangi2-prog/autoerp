# Employer-paid APIT in Payroll and Finance

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

Payroll supports employer-paid APIT on approved monthly and lump-sum schedules. The employer’s tax is recorded as a separate payslip item. Finance debits the salaries and wages account for the benefit and credits APIT payable. Employer-paid APIT leaves employee cash earnings available for ordinary deductions and contributions. The payslip and the approval dialog show the employer liability separately from employee withholding.

For monthly payroll, the reviewed employee assignment uses the published monthly formula, and successive payments credit employer APIT already recorded for the month. The lump-sum workflow uses the approved assessment-year formula and credits prior employer-paid APIT on eligible earnings. Approval rechecks the employer-paid treatment, formula, and sources. Calculations that cross employer-paid and employee-paid histories require assessment review. Reimbursements of earlier employee deductions and terminal payments require separate workflows. [Inland Revenue Table 06](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%206/07.%20APIT_2526_Table_06_Text.pdf)

## Changed files

| Files | Purpose |
| --- | --- |
| `PayrollWithholdingBasis.php`, `CalculatedWithholding.php`, `CalculatedLumpSumWithholding.php` | Carry the employer-paid schedule and calculation treatment. |
| `PayrollWithholdingService.php`, `PayrollAssessmentYearWithholdingService.php`, `PayrollLumpSumWithholdingService.php`, `PayrollOffCycleCalculationService.php`, `PayrollCalculationEngine.php` | Apply the correct monthly or lump-sum calculation, protect paid history, and keep employer APIT out of the employee deduction. |
| `PayRunExecutionService.php`, `PayrollJournalPostingService.php` | Check the recorded tax and carry the exact employer APIT into Finance posting and reversal. |
| `PayrollPayslipItem.php`, `PayrollPayslip.php`, `PayrollPayRun.php` | Identify and retrieve the retained employer APIT using the existing payslip line items. |
| `PayrollTaxTableController.php`, `PayrollWithholdingAssignmentController.php`, `PayrollPayRunController.php` | Validate schedule usage, filter selectors, and show employer APIT in run review. |
| `TaxTablesTab.tsx`, `OffCyclePayRunForm.tsx`, `PayRunManagementPage.tsx`, `PayslipStatement.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Support schedule setup, off-cycle selection, approval, and the employee statement. |
| `PayrollApiTest.php`, `PayrollEngineTest.php` | Verify placement of employer-paid schedules and the published calculations, ledger, and reversal. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document the configuration and remaining statutory work. |

## Verification

- The Finance integration test reproduced employer APIT of 25,000.00 on 300,000.00 monthly pay. The journal balanced at 325,000.00 and reversal retained the original payslip amounts. The same test reproduced 41,422.00 on a bonus of 600,000.00 and credited 1,914.00 from earlier monthly employer APIT.
- Chrome configured both schedules and posted monthly payroll and the bonus using a disposable database. The monthly payment retained an employee contribution of 14,400.00 and paid net cash of 165,600.00. The employer APIT of 1,914.00 posted to a balanced journal of 181,914.00. The bonus paid cash of 600,000.00 and posted employer APIT of 41,422.00 in a balanced journal of 641,422.00.
- Browser checks passed for the off-cycle setup and approval at 320 CSS pixels and the payslip at 320 and 1440 CSS pixels, with zero scoped axe WCAG A/AA violations and no horizontal overflow.
- The full UTC SQLite suite passed with 1,807 tests and 20,182 assertions. The MariaDB Payroll suite passed with 41 tests and 974 assertions. Following the selector filter improvement, the focused API and Finance regression passed with 2 tests and 394 assertions.
- The focused frontend suite passed with 68 tests in 11 files. TypeScript, Payroll ESLint, the production build, Pint on the changed PHP files, scoped Markdown lint, and `git diff --check` passed.

## Deployment

The change uses the existing tax policy and payslip item tables. Approved employer-paid schedules and their rates are configured explicitly. The regression and browser checks used disposable data and Finance postings.
