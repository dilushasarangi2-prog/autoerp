# Published withholding formulas in Payroll

## Resolved finding

Payroll could apply marginal rates but could not represent a published schedule that applies one rate to the full taxable amount and subtracts a fixed deduction. Using the published whole-unit boundaries as marginal brackets produced 6,200.04 on 240,000.00 and 8,000.04 on 100,000.00. Payroll now supports the published formulas and calculates 6,200.00 and 8,000.00 respectively. The method applies to default and employee-assigned schedules. Existing marginal schedules retain their recorded calculation method. [APIT Table 01](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%201/02.%20APIT_2526_Table_01_Text.pdf) · [APIT Table 04](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%204/05.%20APIT_2526_Table_04_Text.pdf)

The tax table editor requires contiguous bands, an open-ended final band, and an explicit fixed amount for each band. Payroll uses the rate and deduction from the matching band. For calendar-month withholding it subtracts the amounts already withheld. If a rounded threshold makes the newly calculated tax due lower than the amount already withheld, payroll asks the operator to review the existing payments. The payslip stores the exact band and shows the rate and fixed deduction. Approval and posting check the saved formula even when the resulting tax is unchanged.

## Changed files

| Files | Purpose |
| --- | --- |
| `2026_12_09_100013_create_payroll_tax_bracket_fixed_deductions_table.php`, `2026_12_09_100014_create_payroll_payslip_withholding_formulas_table.php` | Add tenant-qualified fixed deductions and retained payslip evidence using forward migrations. |
| `PayrollTaxCalculationMethod.php`, `PayrollTaxAssessment.php`, `CalculatedWithholding.php` | Carry the method and matching formula through calculation. |
| `PayrollTaxBracketFixedDeduction.php`, `PayrollPayslipWithholdingFormula.php`, `PayrollTaxBracket.php`, `PayrollTaxTable.php`, `PayrollPayslip.php` | Link the formula to the tax bracket and safeguard the recorded payslip evidence. |
| `PayrollTaxService.php`, `PayrollMonthlyWithholdingService.php`, `PayrollCalculationEngine.php`, `PayRunExecutionService.php` | Calculate the applicable formula, check paid withholding and review evidence, and save the formula in the payroll transaction. |
| `PayrollTaxTableController.php`, `PayrollPayslipController.php` | Validate tax table formulas, control replacement of bracket settings, and return the saved rate and deduction for a statement. |
| `TaxTablesTab.tsx`, `PayslipStatement.tsx`, `payrollTypes.ts` | Provide the calculation method selector and fixed deduction fields with inline validation and display the recorded formula. |
| `PayrollEngineTest.php`, `PayrollApiTest.php` | Cover published results, rounded thresholds, stale approvals, and setup validation and updates. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document the setup and record the remaining assessment-year calculation gap. |

## Verification

- Full SQLite PHPUnit suite passed with 1,804 tests and 20,043 assertions. The focused payroll and architecture SQLite suite passed with 48 tests and 902 assertions. The MariaDB payroll suite passed with 38 tests and 855 assertions.
- A disposable copy of prior payroll data passed migration, rollback, and reapply before any new formula records were written. The comparison matched the prior payroll statuses, gross and net amounts, withholding, and Finance journal references.
- Chrome created both formulas, showed the invalid threshold error inline, assigned the employee-specific table, and approved and posted the payroll run. A direct check of the saved records verified individual amounts of 6,200.00 and 8,000.00, retained formulas, and a Finance journal of 340,000.00 on each side.
- Chrome checked the editor error at 320 CSS pixels and the posted payslip at 320 and 1440 CSS pixels. These checks reported zero axe WCAG A/AA violations and no horizontal overflow.
- Focused Vitest passed with 68 tests in 11 files. TypeScript `tsc --noEmit`, Payroll ESLint, the Vite production build, Pint for the changed PHP files, and `git diff --check` passed.

The assessment-year case remains open. A separate rehearsal reproduced 3,000.00 under the monthly schedule on the 200,000.00 March payment in the published example. The cumulative calculation uses taxable pay of 2,100,000.00 and credits 6,000.00 already withheld, leaving 12,000.00 due. [APIT Table 05 worked example](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%205/06.%20APIT_2526_Table_05_Text.pdf)

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
