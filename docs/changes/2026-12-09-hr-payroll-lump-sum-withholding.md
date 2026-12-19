# APIT lump-sum withholding in off-cycle payroll

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Context and outcome

Off-cycle payroll previously required a manually entered withholding amount. Payroll can now calculate the approved Sri Lankan APIT lump-sum treatment from the annual table, paid AutoERP payroll in the employer’s scope, the selected payment, and reviewed projections. It credits tax recorded on earlier regular payments and lump sums, plus projected regular withholding. The draft retains the formula, sources, projections, estimated annual tax, and credits. [IRD Table 02](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%202/03.%20APIT_2526_Table_02_Text.pdf#page=3)

The approval dialog shows the tax calculation and credits. Approval and posting compare current paid records and the tax formula against the retained evidence. An earlier source payment can only be reversed after its dependent paid assessment has been reversed. A later paid assessment can also block posting an earlier payment that would have changed its sources.

The automated calculation uses paid history from the selected payer scope. Outside payroll and earlier mixed-category payslips require a reviewed amount. The payroll operator selects the applicable statutory treatment. Terminal benefits and employer-paid tax remain separate audit findings.

## Changed files

| Files | Purpose |
| --- | --- |
| `2026_12_09_100018_create_payroll_payslip_lump_sum_withholdings_table.php`, `PayrollPayslipLumpSumWithholding.php` | Add a tenant-qualified snapshot of the projections, annual assessment, and withholding credits. |
| `PayrollLumpSumProjection.php`, `CalculatedLumpSumWithholding.php`, `CreateOffCyclePayRunData.php`, `CalculatedPayslipDTO.php` | Carry the optional projection and calculated evidence through the off-cycle workflow. |
| `PayrollLumpSumWithholdingService.php`, `PayrollOffCycleCalculationService.php`, `PayrollAssessmentYearWithholdingService.php`, `PayRunExecutionService.php` | Calculate and store the withholding, reuse paid-history logic and source links, and enforce freshness and chronological order. |
| `PayrollPayslip.php`, `PayrollPayRun.php`, `PayrollPayRunController.php`, `PayrollPayslipController.php`, `PayrollTaxTableController.php`, `Routes/api.php` | Connect the evidence to its payslip and run, protect the API boundary, and support the annual tax table lookup. |
| `OffCyclePayRunForm.tsx`, `PayRunManagementPage.tsx`, `PayslipStatement.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Collect projected amounts, show the calculation at approval, and show the tax year and formula on the payslip. |
| `PayrollEngineTest.php`, `PayrollApiTest.php` | Verify the published amounts, credits, stale inputs, posting order, and API request and evidence boundaries. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Explain setup, review, and corrections and track remaining statutory cases. |

## Verification

- The complete SQLite suite passed in UTC with 1,806 tests and 20,151 assertions. MariaDB Payroll passed with 40 tests and 943 assertions. The focused frontend suite passed with 68 tests in 11 files.
- The end-to-end browser workflow reproduced withholding of 36,000.00 for April and 133,200.00 for December. The saved Finance journals balanced at 600,000.00 and 800,000.00 on each side. The December snapshot and approval both showed the earlier 36,000.00 credit.
- Chrome checked form validation and approval at 320 CSS pixels and the payslip at 320 and 1440 CSS pixels. The scoped axe checks reported zero WCAG A/AA violations and no horizontal overflow.
- A disposable historical SQLite copy passed migration, rollback, and reapplication before any new lump-sum records were created. Existing paid amounts and Finance references matched throughout.

## Deployment and rollback

The forward migration adds a table. Retain its assessment records and their source links during a code rollback after use. Reconcile any data restoration against the Finance ledger and the recorded payments.
