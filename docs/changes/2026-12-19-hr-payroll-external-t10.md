# Prepare T-10 certificates from external payroll evidence

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The previous certificate workflow started from a paid AutoERP payslip. It also omitted earlier remuneration when a paid payslip used a documented withholding opening balance. The prescribed T-10 records paid remuneration and supports a zero deduction. [IRD amended T-10 instructions](https://www.ird.gov.lk/en/Downloads/Forms_APIT_Doc/APIT_T10_2526_AMD_EST.pdf#page=2) · [IRD annual APIT statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=2)

Payroll can now select an employee with a reviewed tax identity and record the original external payroll references, verified employer, classification, pay-sheet serial, payout window, and exact amounts. The employee can be a former employee retained in the issuing workspace. Preparation uses payout dates for the assessment year and preserves verified service dates. AutoERP calculates the worksheet totals, incorporates reconciled AutoERP payroll for the same payer, and checks that outstanding cumulative opening evidence is covered. The external payout window has to be separate from AutoERP payouts for that payer. Issuance checks the reviewed worksheet again before saving the employer-signed PDF. The register retains the source references. Publication and delivery continue through the same register. The change uses the existing certificate and payroll tables.

## Files changed

| Files | Change |
| --- | --- |
| `EmployeeQueryService.php`, `PayrollApitCertificateIssuanceController.php`, `app/Modules/Payroll/Routes/api.php` | Add scoped employee selection and authorized external preparation and upload. |
| `PayrollApitCertificateIssuance.php`, `PayrollApitCertificateReview.php` | Reconcile external evidence with paid payroll and opening balances, derive exact totals, and retain the evidence in the signed certificate. |
| `EmployeePayslipPage.tsx`, `ExternalApitCertificate.tsx`, `ApitCertificateIssuance.tsx`, `ApitCertificateReview.tsx`, `IssuedApitCertificates.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Add staff data entry and source-reference review while reusing the signing worksheet and PDF upload. |
| `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Verify and document external preparation, overlap checks, and the issued evidence. |

## Verification

- The focused UTC SQLite suite passed with 17 tests and 447 assertions. It checked a former employee with no paid AutoERP payslip, a zero deduction with positive remuneration, overlapping payouts, a mismatched payer or workspace, a stale worksheet, and exact combined withholding and remittances.
- The HR, Payroll, Finance, and architecture suite passed on disposable MariaDB with 153 tests and 5,717 assertions.
- A browser rehearsal prepared the worksheet and recorded a synthetic signed PDF for a former employee without a paid AutoERP payslip. The register preserved the external evidence reference and served the exact uploaded bytes. Scoped axe and layout checks passed for the form at 320 CSS pixels and the worksheet at 1,440 CSS pixels. Keyboard focus returned to the launch button when the dialog closed.
- The focused frontend suite passed with 99 tests across 15 files. TypeScript, repository-wide ESLint, the production build, scoped PHP Pint, scoped Markdown lint, and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
