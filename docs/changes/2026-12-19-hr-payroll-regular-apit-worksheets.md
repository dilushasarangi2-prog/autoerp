# Prepare regular payroll APIT worksheets

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

Payroll can record annual filing particulars in the existing versioned employment evidence workflow. The particulars capture the employee's name with initials, designation, annual employer service dates, source reference, and the Schedule 03 address and threshold confirmation when applicable. Saving checks the HR tax identity version the reviewer opened. An HR correction or withdrawal makes the previous particulars stale. The address is encrypted with the other evidence and is available through the authorized Schedule 03 worksheet. Review and history show only whether an address is recorded.

The employer's annual review checks the pay-sheet serial, HR tax identity, service dates and employment classification. It identifies disagreements between branches and retains the primary and secondary APIT columns separately. Schedule 01 includes the employee TIN and counts employer-paid APIT as a non-cash benefit and as tax. A Schedule 03 candidate needs reviewed threshold evidence and an address. The worksheet columns follow the current workbook layout. [Schedule 01 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_01_wef_YA2526_v1.xlsm) · [Schedule 03 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_03_wef_YA2526_v1.xlsm) · [Employee TIN notice](https://www.ird.gov.lk/en/Lists/Latest%20News%20%20Notices/Attachments/764/SEC_PN_APIT_2026-01_E.pdf) · [Non-cash benefit circular](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Non%20Cash%20Benefits/SEC_2022_E_05%28Rev%29.pdf#page=4)

Worksheet downloads require annual review and pay-run permissions. They use the selected payslip's verified legal employer and assessment year, with branch coverage checked before any file is sent. The reviewer confirms reconciliation across all branches and payroll recorded outside AutoERP. The export stops when employer coverage, employment classification, external opening figures or employee schedule eligibility is unresolved. Payroll imports the CSV into the IRD workbook for validation. [Annual statement guide](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [Current IRD schedules](https://www.ird.gov.lk/en/downloads/sitepages/schedules.aspx)

## Files changed

| Area | Files |
| --- | --- |
| Annual review, filing evidence and worksheets | `PayrollApitAnnualReview.php`, `PayrollApitWorksheetCsv.php`, `PayrollApitCertificateEvidence.php`, `PayrollApitCertificateReview.php`, `PayrollApitAnnualReviewController.php`, `PayrollApitCertificateReviewController.php`, Payroll `routes/api.php` |
| Shared CSV handling | `PayrollTerminalBenefitAnnualReviewController.php`, `PayrollTerminalBenefitScheduleWorksheet.php` |
| Employee payslip reviews | `EmployeePayslipPage.tsx`, `ApitAnnualReview.tsx`, `ApitAnnualFilingFields.tsx`, `ApitCertificateEmploymentEvidence.tsx`, `payrollTypes.ts`, `payrollApi.ts` |
| Regression coverage and guidance | `PayrollApitRemittanceWorkflowTest.php`, `EmployeePayslipPage.test.tsx`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The Payroll workflow tests exercised both downloads, CSV columns and amounts, leading zeros, NIC and passport exclusivity, masked identity and address data, stale reviews, restricted branches and permissions, and reversal of supplemental payroll.
- SQLite and disposable MariaDB each passed 174 targeted HR, Payroll, Finance, migration, and tenant-isolation tests with 6,496 assertions.
- All 78 HR and Payroll frontend tests passed. TypeScript, scoped ESLint and PHP Pint, the production build, Markdown lint and whitespace checks passed.
- Chrome and axe passed for the filing form and worksheet controls at 320 and 1,440 CSS pixels. Chrome saved and reloaded the filing review against the real backend and restored keyboard focus after closing the annual review. The synthetic browser employer had unverified paid records, so the browser run checked the real refusal and used a simulated clear coverage response for the controls. Both successful CSV downloads were verified against the real application in the SQLite and MariaDB integration tests.

## Open verification

- Payroll still needs a reviewed workflow for ambiguous zero-withholding cases and annual totals that include earlier external payroll. Schedule 03 handles clearly eligible primary-employment cases within the supported years.
- The IRD workbook and published guidance informed the output. Live filing with the employer's records remains an implementation check.
