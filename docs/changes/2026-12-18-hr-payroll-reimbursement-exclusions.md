# Apply reviewed reimbursement exclusions in payroll

## Outcome

Both regular and off-cycle payroll treated all reimbursement adjustments as taxable employment income. The Inland Revenue Act excludes expenses incurred on the employer's behalf and eligible dental, medical, and health insurance reimbursements offered on equal terms to all full-time employees in the same grade. Taxable medical reimbursements remain within the ordinary withholding rules. [Inland Revenue Act, section 5](https://www.ird.gov.lk/ta/publications/Acts_Income%20Tax_2017/IRA_Cons_Act_-_2025_Changes.pdf#page=13) · [IRD employment income guidance](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2023-2024/Guide%20Line/09.%20APIT_2324_Guideline.pdf#page=2) · [IRD Table 02](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%202/03.%20APIT_2526_Table_02_Text.pdf#page=1)

Payroll can now record reviewed **Employer expense reimbursements** and **Eligible medical reimbursements** with evidence references. They increase cash paid and appear separately in the pay-run approval and payslip. The regular calculation and its approval and posting checks exclude the reviewed amounts from APIT. A supplementary run containing only excluded reimbursements uses zero withholding and contributions. Mixed supplementary runs assess only taxable earnings, and historical calculations recover that split from saved payroll lines. Existing generic taxable reimbursements keep their classification.

Finance posts reviewed employer expenses to the **Operating Expense** role, separately from salaries, through the paying workspace's **Payroll Pay Run** posting profile. The default Finance seed provides the new mapping. Existing custom profiles need the `operating_expense` line pointing at the organization's approved expense account. This workflow recognizes an unbooked expense paid through payroll. Previously booked expenses must be settled against their source in Finance. No schema migration or historical rewrite is required.

## Files changed

| Files | Change |
| --- | --- |
| `AdjustmentType.php`, `PayslipItemType.php`, `PayrollAdjustmentController.php` | Provide explicit reviewed adjustment types and validate the payout amount and evidence reference. |
| `PayrollCalculationEngine.php`, `PayrollOffCycleCalculationService.php`, `PayrollAssessmentYearWithholdingService.php`, `PayrollLumpSumWithholdingService.php`, `PayRunExecutionService.php` | Preserve cash, separate taxable pay, verify approved amounts, and reconstruct dated withholding history. |
| `PayrollJournalPostingService.php`, `FinanceSeeder.php` | Use the existing Finance operating expense account role for expenses incurred on the employer's behalf. |
| `PayrollPayRun.php`, `PayrollPayRunController.php`, `PayrollAdjustmentPage.tsx`, `OffCyclePayRunForm.tsx`, `PayRunManagementPage.tsx`, `PayslipStatement.tsx`, `payrollTypes.ts` | Show reviewed classifications, payable amounts, and automatic zero withholding for excluded-only payments. |
| `PayrollEngineTest.php`, `PayrollApiTest.php`, `PayrollAdjustmentPage.test.tsx`, `EmployeePayslipPage.test.tsx`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Verify regular and supplementary calculations, taxable reimbursement compatibility, accounting, and the user workflow. |

## Verification

- The full UTC SQLite suite passed with 1,817 tests and 20,940 assertions.
- Focused SQLite Payroll and schema checks passed with 54 tests and 1,180 assertions. The new engine test posted a regular payment and an excluded-only supplementary payment, then confirmed that a mixed LKR 1,500 off-cycle payment with LKR 1,000 of taxable reimbursement withheld LKR 100 and carried LKR 1,000 forward for the following assessment.
- The HR, Payroll, Finance, and schema suite passed on disposable MariaDB 10.4.32 with 253 tests and 7,120 assertions.
- TypeScript, repository-wide ESLint, scoped PHP Pint, the production build, Markdown lint, and `git diff --check` passed. The targeted HR, Payroll, and route-entitlement Vitest suite passed with 91 tests in 11 files.
- Chrome verified both adjustment types, supplementary approval, posting, and the payslip. Scoped axe and layout checks passed at 320 and 1,440 CSS pixels across the tested screens. The disposable Finance journal balanced at LKR 600.25, including LKR 500.25 booked as an operating expense. APIT was zero.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
