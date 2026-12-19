# Apply APIT salary arrears credits in supplementary payroll

## Outcome

Payroll can calculate the section 96A credit for a qualifying prior-year salary arrears payment. A supplementary run uses the selected retroactive pay, the approved current assessment-year schedule, paid payroll in the paying workspace, and the reviewed projections. Staff enter the prior periods, the amounts attributed to each, the original taxable pay and deductions, the recomputed prior-year tax, and the entitlement and worksheet reference. Payroll validates the dates and reconciles the allocations to the selected amount. Where an adjustment has dated payslip evidence, the worksheet periods must cover those dates. [IRD salary arrears circular](https://www.ird.gov.lk/en/publications/Circulars_Circulars/SEC_2026_E_05_E.pdf) · [Section 96A](https://www.ird.gov.lk/en/publications/Acts_Income%20Tax_2017/IR_Act_No_11-2026_E.pdf#page=20)

The credit is the positive difference between the current-year incremental tax and the recomputed prior-year tax net of deductions, capped at the withholding on the payment. Approval and posting recheck the calculation and source payslips. Payslips retain the calculated credit and the actual amount withheld. Later lump-sum and cumulative calculations account for the earlier credit so it is applied once.

The workflow requires qualifying evidence and reviewed prior-year worksheet figures. Use a separate supplementary run for the qualifying arrears when a payment also contains same-year adjustments. Corrections after remittance and preparation of the employer's T-10 remain open.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_18_100006_create_payroll_payslip_arrears_credits_table.php`, `PayrollPayslipArrearsCredit.php`, `PayrollPayslip.php`, `PayrollPayRun.php`, `PayrollPayslipLumpSumWithholding.php` | Retain tenant-qualified credit evidence, and expose credit totals linked to later calculations. |
| `PayrollSalaryArrearsCredit.php`, `PayrollOffCycleCalculationService.php`, `PayrollLumpSumWithholdingService.php`, `PayrollAssessmentYearWithholdingService.php`, `PayRunExecutionService.php` | Calculate and recheck the limited credit, persist it with the payslip, and account for earlier credits. |
| `PayrollLumpSumProjection.php`, `CalculatedLumpSumWithholding.php`, `PayrollPayRunController.php`, `PayrollPayslipController.php` | Validate the worksheet input and expose credit details for approval and on the payslip. |
| `SalaryArrearsCreditFields.tsx`, `OffCyclePayRunForm.tsx`, `PayrollAdjustmentPage.tsx`, `PayRunManagementPage.tsx`, `PayslipStatement.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Enter reviewed arrears and period evidence, and show the withholding breakdown. |
| `PayrollEngineTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Exercise the workflow and document evidence requirements and remaining gaps. |

## Verification

- The full UTC SQLite suite passed with 1,813 tests and 20,724 assertions.
- The focused SQLite suite covered Payroll API, migration and retained-history checks, and the new credit calculation. The regression checked zero and capped credits, draft cleanup, approval, posting, and the handling of previously credited amounts.
- The Finance, Payroll and schema suite on disposable MariaDB 10.4.32 passed with 131 tests and 5,029 assertions.
- TypeScript, scoped ESLint, and the production build passed. The HR, Payroll and route entitlement Vitest suite passed with 90 tests in 11 files.
- The forward migration applied to a disposable SQLite installation. Earlier payslips, Finance journals and direction evidence matched the source copy. Chrome verified reviewed adjustment entry, form validation, approval, posting, and payslip output. Scoped axe and width checks passed at 320 CSS pixels for adjustment entry and at 320 and 1,440 CSS pixels for the credit form, approval, and payslip. Database readback confirmed LKR 48,000 credited, LKR 156,000 withheld, LKR 744,000 payable to the employee, and Finance debits and credits totaling LKR 900,000 on each side.
- Scoped PHP Pint, Markdown lint, and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
