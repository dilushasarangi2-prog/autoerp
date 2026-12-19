# Account for non-cash benefits in regular payroll

## Outcome

Regular payroll previously had only cash earnings to represent a taxable benefit such as use of an employer vehicle. A disposable rehearsal recorded a LKR 10,000 vehicle benefit as an allowance and increased gross cash pay from LKR 250,000 to LKR 260,000.

Payroll setup now supports a **Non-cash benefit** component with explicit tax and contribution settings. Salary structures use the reviewed amount or percentage. Taxable benefits enter the withholding calculation, and the contribution base includes benefits marked for contributions under the applicable rules. Cash gross, net pay and the salary journal use cash earnings. Approval and the payslip display the benefit separately. [IRD Table 01](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%201/02.%20APIT_2526_Table_01_Text.pdf) · [IRD non-cash benefit valuation](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Non%20Cash%20Benefits/SEC_2023_E_02.pdf)

Payroll stores the benefit's classification and amount in the existing payslip line. Approval and posting check those lines against current setup. Subsequent annual withholding uses taxable-pay evidence, with a fallback that includes taxable benefits on the saved lines. The current schema stores both types as text. Deploy application code and workers that understand the new value before configuring benefits. Amounts for earlier cash allowances require review against the original payroll and delivery evidence.

Payroll users supply the reviewed valuation. Preparation of the T-10 and allocation of general IRD remittances remain open.

## Files changed

| Files | Change |
| --- | --- |
| `SalaryComponentType.php`, `PayslipItemType.php`, `PayrollComponentController.php`, `PayrollStructureController.php` | Support the new component in existing setup and structure workflows. |
| `PayrollCalculationEngine.php`, `PayrollAssessmentYearWithholdingService.php` | Separate benefit values from cash earnings and include them in the applicable tax and contribution calculations. Preserve the split during historical reconstruction. |
| `PayrollPayRun.php`, `PayrollPayRunController.php` | Read the benefit total from saved payslip lines for run review. |
| `payrollTypes.ts`, `SalaryComponentsTab.tsx`, `PayrollComponentSelect.tsx`, `PayRunManagementPage.tsx`, `PayslipStatement.tsx` | Show the new component and distinguish benefits from cash pay through setup, approval, and the statement. |
| `PayrollApiTest.php`, `PayrollEngineTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Verify setup, tax, cash and ledger outcomes, and document the workflow. |

## Verification

- The full UTC SQLite suite passed with 1,814 tests and 20,748 assertions.
- Focused SQLite Payroll and architecture coverage passed with 13 tests and 482 assertions. The regression covers taxable and exempt benefits, stale setup at posting, and historical withholding.
- The Finance, Payroll and schema suite on disposable MariaDB 10.4.32 passed with 132 tests and 5,053 assertions.
- TypeScript, scoped ESLint, scoped PHP Pint, and the production build passed. The HR, Payroll, and route entitlement Vitest suite passed with 90 tests in 11 files.
- Chrome verified the salary component, structure, calculation, approval, Finance posting, and payslip. Scoped axe and layout checks passed at 320 CSS pixels across the tested screens and at 1,440 CSS pixels for the component settings and payslip.
- Disposable Finance readback confirmed a LKR 10,000 vehicle benefit, LKR 260,000 taxable pay, LKR 250,000 gross cash pay, LKR 9,800 withheld and LKR 220,200 payable after contributions. The salary journal balanced at LKR 250,000.
- Markdown lint and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
