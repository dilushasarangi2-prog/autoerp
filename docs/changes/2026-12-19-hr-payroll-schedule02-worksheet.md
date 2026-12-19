# Download reviewed Schedule 02 worksheet data

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The older portal guide shows a different order from the current Schedule 02 workbook. The new employer worksheet follows the 15 columns in the published workbook effective April 1, 2025. It keeps reviewed serials and identifiers as text in the CSV file, formats civil dates as `MM/DD/YYYY`, and distinguishes gross cash, non-cash benefits, the original amount retained, and the actual amount remitted. The direction date is the written issue date. [IRD Schedule 02 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm) · [IRD Schedule 02 field explanations](https://www.ird.gov.lk/en/eServices/Lists/FilingReturns/Attachments/14/Quick_Guide_APIT_2021_V8.pdf#page=17)

The download requires Payroll view and posting permissions plus confirmation of full branch reconciliation. It checks the employer and assessment year in authorized workspaces across all pages. If any award needs evidence, settlement, or a filing decision, the request returns an error before sending the CSV. The file uses the current reviewed HR identifier, includes a verified TIN or a matching assessment-year exception, and uses private no-store caching. Payroll imports the worksheet into the applicable IRD workbook, converts it there, and verifies the converted file with the IRD tool. [IRD schedule verification instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_e-Ser_Guide_Common_25_26.pdf#page=3)

## Files changed

| Area | Files |
| --- | --- |
| Annual review and worksheet download | `PayrollTerminalBenefitAnnualReview.php`, `PayrollTerminalBenefitScheduleWorksheet.php`, `PayrollTerminalBenefitAnnualReviewController.php`, Payroll `Routes/api.php` |
| Employer review and confirmation | `PayrollTerminalBenefitsPage.tsx`, `TerminalBenefitAnnualReview.tsx`, `TerminalBenefitScheduleWorksheet.tsx`, `TerminalBenefitDetail.tsx` |
| Regression coverage and workflow documentation | `PayrollTerminalBenefitWorkflowTest.php`, `PayrollTerminalBenefitsPage.test.tsx`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- SQLite and disposable MariaDB each passed 173 targeted HR, Payroll, Finance, migration, and tenant-isolation tests with 6,315 assertions. The workflow covers cash, non-cash benefits, retained and remitted tax, direction dates, workspace access, and stale evidence.
- All 75 tests in 11 HR and Payroll frontend files passed. TypeScript, Payroll ESLint, Pint on the changed PHP files, and the production build passed.
- All 15 worksheet columns exactly matched the current IRD workbook. Chrome completed the download using synthetic data and preserved leading zeros. Keyboard navigation and axe checks passed at 320 and 1,440 CSS pixels.
- Conversion in the IRD workbook and verification with the IRD tool remain part of the filing workflow.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
