# Keep APIT employment evidence with the paying employer

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

A workspace can pay the same employee under two legal employers in one assessment year. The previous APIT review selected the newest employment evidence for the workspace before comparing the employer. Recording a successor's evidence hid the earlier employer's classification and filing particulars from its own payroll. A withdrawal could also target the latest workspace entry even when the selected payslip belonged to a different employer.

Certificate and annual reviews now find the latest revision for the payer attached to the selected payroll. Recording and withdrawing evidence check that payer's expected version and keep a single increasing revision sequence for the workspace audit. Each new withdrawal stores the payer inside the encrypted record. Older withdrawals still apply to the entry they originally closed. The evidence history retains earlier employers and identifies each with the ending digits of its TIN.

## Files changed

| Area | Files |
| --- | --- |
| Payroll evidence retrieval and version checks | `PayrollApitCertificateEvidenceRevision.php`, `PayrollApitCertificateEvidence.php`, `PayrollApitCertificateReview.php`, `PayrollApitAnnualReview.php`, `PayrollApitCertificateReviewController.php` |
| Payslip evidence history | `ApitCertificateEmploymentEvidence.tsx`, `payrollTypes.ts` |
| Regression coverage and guidance | `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The regression registers two verified payers for the same employee and year in one workspace. It checks that each certificate review keeps its own classification, the original employer still has classified withholding in the annual review, a wrong-payer version is rejected, and a withdrawal affects only the selected payer. Paginated history identifies both employers and attributes a legacy withdrawal to the payer of its preceding revision.
- SQLite and disposable MariaDB each passed 174 targeted HR, Payroll, Finance, migration, and tenant-isolation tests with 6,537 assertions.
- All 78 HR and Payroll frontend tests passed. TypeScript, scoped ESLint and PHP Pint, the production build, Markdown lint, and whitespace checks passed.
- Chrome opened both paid payslips against the same synthetic database, verified their separate classifications and the masked employer labels in history, and restored keyboard focus when the review closed. The history passed axe and width checks at 320 and 1,440 CSS pixels.
