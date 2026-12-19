# Review zero APIT withholding against the applicable Schedule 03 threshold

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The annual APIT worksheet now supports two documented Schedule 03 cases that previously stayed in generic review. Payroll can use verified annual gross remuneration for a primary employment with uneven pay or a prior employer, and verified combined monthly remuneration for resident secondary employment. The fields are available in the employee's filing particulars. The annual review shows this employer's gross figures and the last paid date for the reviewer to match. [IRD Schedule 03 guidance](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=4) · [IRD Table 05](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%205/06.%20APIT_2526_Table_05_Text.pdf#page=1) · [IRD Table 07](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%207/08.%20APIT_2526_Table_07_Text.pdf#page=1)

The backend checks for actual zero withholding, a single reviewed employment category, matching annual evidence in all paying workspaces, and a verified amount below the applicable limit. The annual basis includes known prior-employer taxable pay in the minimum the reviewer must account for. The worksheet prints the correct primary or secondary label and only the filing employer's amounts. Changes to the matched payroll values or payout date reopen the review.

## Files changed

| Area | Files |
| --- | --- |
| Payroll threshold review, validation and export | `ApitSchedule03Basis.php`, `PayrollApitAnnualReview.php`, `PayrollApitCertificateEvidence.php`, `PayrollApitCertificateReviewController.php` |
| Annual and certificate review screens | `ApitAnnualFilingFields.tsx`, `ApitAnnualReview.tsx`, `ApitCertificateEmploymentEvidence.tsx`, `payrollTypes.ts` |
| Regression coverage and guidance | `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- Regression coverage includes the strict monthly boundary, correctly classified secondary rows, prior-employer income used for the threshold without entering the filing figures, and a reversed payout that makes a reviewed basis stale.
- SQLite and disposable MariaDB each passed 176 targeted HR, Payroll, Finance, migration, and tenant-isolation tests with 6,672 assertions.
- All 78 HR and Payroll frontend tests passed. TypeScript, scoped ESLint and PHP Pint, the production build, Markdown lint, and whitespace checks passed.
- Chrome saved the review on a freshly seeded, posted LKR payslip, reopened the annual review, and downloaded a Schedule 03 CSV containing the secondary employment row. Axe and width checks passed at 320 and 1,440 CSS pixels.

## Open verification

- Mixed primary and secondary periods under the same legal employer still need a filing decision. The current Schedule 03 workbook provides one employment type per row. Other reasons for zero withholding and external payroll without a posted opening balance remain open.
