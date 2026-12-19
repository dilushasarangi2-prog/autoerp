# Record reviewed employment evidence for APIT certificates

## Outcome

The amended T-10 calls for the primary or secondary employment designation and the employee's pay-sheet serial. AutoERP's tax-table assignments record the calculation schedule and its assessment reference. Payroll now has a separate evidence review so users can record classification supported by the employee's declaration or the employer's verified record of sole employment. The IRD employer guideline exempts sole employment from the primary declaration requirement and permits only one primary employment at a time. The secondary employment declaration also records inputs that affect withholding rates, so certificate evidence supports reporting independently of tax-table selection. [Amended IRD T-10](https://www.ird.gov.lk/en/Downloads/Forms_APIT_Doc/APIT_T10_2526_AMD_EST.pdf) · [IRD employer guideline, sections 7–9](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Guide/APIT_2526_Guideline.pdf#page=3) · [IRD forms register](https://www.ird.gov.lk/en/Downloads/SitePages/Forms.aspx) · [IRD Table 07](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%207/08.%20APIT_2526_Table_07_Text.pdf)

Payroll saves employment periods and a pay-sheet serial for the employee, paying workspace, and assessment year. Periods must stay within the year and cannot overlap. The certificate review checks every source payout date. It shows a classification for the combined payroll only when the evidence supports the same classification for all source payouts. It flags incomplete coverage and periods that used both classifications. The application keeps the reference to the reviewed evidence. The original signed declaration stays in the organization's source records.

Revisions and withdrawals preserve the original data in an encrypted, append-only table. Writes require the expected version, and concurrent first reviews use the same employee lock even when they start from different payslips. A changed legal employer TIN stops application of evidence linked to the previous payer. The stale review also cannot submit new evidence until the user reloads the current paying employer. Readers need certificate review access. Recording or withdrawing evidence also needs `payroll.apit-certificates.evidence.manage`.

The deployment adds one table. Apply the normal module migrations and synchronize the permission catalog with `php artisan tenant:permissions:sync`. Custom roles need a grant for the new permission. Signed T-10 issuance and delivery, historical legal employer coverage across workspaces, and managing evidence without an available paid payslip remain open.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_18_120001_create_payroll_apit_certificate_evidence_revisions_table.php`, `PayrollApitCertificateEvidenceRevision.php`, `ApitEmploymentClassification.php` | Add a retained, encrypted evidence revision and the statutory classification options. |
| `PayrollApitCertificateEvidence.php`, `PayrollApitCertificateReview.php`, `PayrollApitCertificateReviewController.php` | Validate evidence dates, preserve revisions under a version and employer check, and confirm coverage for each source payout. |
| `PayrollAuthorizationService.php`, `app/Modules/Payroll/Routes/api.php` | Protect evidence reads and writes through the certificate review and dedicated management permission. |
| `ApitCertificateEmploymentEvidence.tsx`, `ApitCertificateReview.tsx`, `EmployeePayslipPage.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Add the evidence form, dated source labels, correction and withdrawal, and paginated history. |
| `Modal.tsx` | Keep the review title and close control available while scrolling through the evidence. |
| `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Verify the lifecycle and access boundaries and document the workflow. |

## Verification

- The full UTC SQLite suite passed with 1,819 tests and 21,040 assertions.
- The focused SQLite APIT workflow and architecture suite passed with 13 tests and 222 assertions. It verified adjacent and overlapping periods, uncovered payout dates, mixed classification, stale writes across two payslips, a change in employer TIN, withdrawal and restoration, ciphertext, retained history, read versus write permissions, and tenant-qualified schema constraints.
- Disposable MariaDB 10.4.32 passed 149 tests and 5,479 assertions across HR, Payroll, Finance, schema, and tenant isolation.
- The migration was applied, rolled back, and reapplied on a copy of an existing SQLite database. The rehearsal verified the 41 existing payslips, 34 pay runs, and 4 tax identity revisions were identical before and after, with valid foreign keys and database integrity.
- The HR, Payroll, route-entitlement, and shared dialog Vitest suite passed with 95 tests in 13 files. TypeScript, repository-wide ESLint, scoped PHP Pint, the production build, Markdown lint, and `git diff --check` passed.
- Chrome verified saving and withdrawing evidence, opening the saved record in the editor, overlap validation, retained history, and the review's original payroll amounts. Scoped axe and layout checks passed at 320 and 1,440 CSS pixels. The dialog close control remained visible when scrolling, and keyboard focus returned to the payslip action when the dialog closed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
