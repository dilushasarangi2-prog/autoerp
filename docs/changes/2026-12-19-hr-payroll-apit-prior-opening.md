# Reconcile APIT withholding carried from a prior employer

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

Table 05 uses employment income from a prior employer's T-10 in cumulative withholding. The annual statement and T-10 report the pay and tax of the employer filing or issuing them. AutoERP previously asked for external payroll reconciliation for every positive opening balance, including one supported entirely by another employer's T-10. [IRD Table 05](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%205/06.%20APIT_2526_Table_05_Text.pdf#page=1) · [Annual statement guide](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [IRD T-10 instructions](https://www.ird.gov.lk/ta/Downloads/Forms_APIT_Doc/APIT_T10_2526_EST.pdf#page=2)

Payroll can verify the other employer's TIN and T-10 reference from the paid payslip that used the balance. AutoERP binds the review to the current HR identity revision and to the recorded date, taxable pay, withholding, and source reference. An identical recorded balance in another payslip in the same scope uses the same review. HR tax identity corrections invalidate the review. Earlier proof remains encrypted in evidence history and the UI shows only the ending digits of the other employer's TIN.

After verification, the annual worksheet and ordinary T-10 use this employer's own figures. The source review identifies payments that still need reconciliation. Zero-withholding cases that depend on prior-employer payroll stay in schedule review. Existing signed certificates with same-employer external payments continue through the external certificate correction workflow.

## Files changed

| Area | Files |
| --- | --- |
| Opening evidence, read and write checks | `PayrollApitOpeningEvidence.php`, `PayrollApitCertificateEvidence.php`, `PayrollApitCertificateReview.php`, `PayrollApitCertificateReviewController.php` |
| Annual review and certificate preparation | `PayrollApitAnnualReview.php`, `PayrollApitCertificateIssuance.php` |
| Payslip and annual review screens | `ApitCertificateEmploymentEvidence.tsx`, `ApitCertificateReview.tsx`, `ApitAnnualReview.tsx`, `payrollTypes.ts`, `payrollApi.ts` |
| Regression coverage and guidance | `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- Workflow assertions cover matching repeated balances, wrong payer and stale identity rejection, masked evidence, release and reinstatement of the worksheet block, employer-only worksheet figures, and ordinary T-10 preparation alongside the existing external payroll path.
- SQLite and disposable MariaDB each passed 174 targeted HR, Payroll, Finance, migration, and tenant-isolation tests with 6,583 assertions.
- All 78 HR and Payroll frontend tests passed. TypeScript, scoped ESLint and PHP Pint, the production build, Markdown lint, and whitespace checks passed.
- Chrome recorded the prior employer's evidence against a paid synthetic payslip and verified that the review cleared, the new employer's totals were preserved, history masked the other employer's TIN, and keyboard focus returned to the opener. The form passed axe and width checks at 320 and 1,440 CSS pixels.

## Open verification

- The annual review still needs a way to reconcile the detailed amounts from earlier external payroll belonging to the current payer. Ambiguous zero-withholding cases and corrections that move amounts between employers on an already signed external certificate require separate review.
