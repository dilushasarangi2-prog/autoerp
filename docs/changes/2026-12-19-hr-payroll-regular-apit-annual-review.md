# Review regular payroll for the annual APIT statement

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The current IRD workbooks distinguish primary and secondary withholding in Schedule 01 and restrict Schedule 03 to zero withholding due to remuneration below the threshold. Schedule 01 requires a valid employee TIN from 2025/2026. The former Payroll view supported an employee T-10 review and the separate terminal-benefit schedule, leaving annual regular payroll reconciliation manual. [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [IRD Schedule 01 TIN notice](https://www.ird.gov.lk/en/Lists/Latest%20News%20%20Notices/Attachments/764/SEC_PN_APIT_2026-01_E.pdf)

The new review starts from a confirmed paid payslip. It groups paid payroll for the same verified employer across authorized branches in the April-to-March assessment year. It shows only coverage indicators for payroll outside the reviewer's access. The report reuses the T-10 checks for payslip items, the posted LKR journal, and the preserved withholding basis. It reports primary, secondary, and unclassified tax separately, includes employer-paid APIT, and excludes reversed payroll. Employee amounts stay hidden when any of their included payments fails reconciliation. Duplicate serials, identity documents, and TINs are checked across all pages without returning those values.

Zero withholding is reviewed separately. The initial Schedule 03 candidate check covers positive remuneration in 2025/2026 and 2026/2027, documented primary employment, and gross amounts strictly below both the monthly and annual limits. Cases with earlier payroll evidence, other employment classifications, amounts on the threshold, or incomplete payment evidence need review. The worksheets still require verified filing particulars and full branch and external records. [Schedule 01 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_01_wef_YA2526_v1.xlsm) · [Schedule 03 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_03_wef_YA2526_v1.xlsm)

## Files changed

| Area | Files |
| --- | --- |
| Annual payroll review and shared source checks | `PayrollApitAnnualReview.php`, `PayrollApitPaidEvidence.php`, `PayrollApitCertificateReview.php`, `PayrollApitCertificateEvidence.php`, `PayrollApitAnnualReviewController.php`, Payroll `Routes/api.php` |
| Payroll review dialog | `EmployeePayslipPage.tsx`, `ApitAnnualReview.tsx`, `payrollTypes.ts`, `payrollApi.ts` |
| Regression coverage and guidance | `PayrollApitRemittanceWorkflowTest.php`, `EmployeePayslipPage.test.tsx`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- SQLite and disposable MariaDB each passed 174 targeted HR, Payroll, Finance, migration, and tenant-isolation tests with 6,412 assertions. The APIT tests exercised mixed employment, employer-paid tax, reversal, lower-income payroll, required Schedule 01 TIN, cross-page duplicate warnings, and restricted branches.
- All 76 HR and Payroll frontend tests passed in 11 files. TypeScript, Payroll ESLint, scoped PHP Pint, and the production build passed.
- Chrome and axe passed at 320 and 1,440 CSS pixels. The browser opened the report from an actual paid synthetic payslip, checked the year, paying employer and posted amounts, confirmed identifiers stayed out of the response, and restored keyboard focus on close.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
