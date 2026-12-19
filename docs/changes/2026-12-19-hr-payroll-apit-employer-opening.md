# Reconcile the current employer's earlier payroll for annual APIT

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

Payroll can reconcile a carried-forward balance against the current legal employer's earlier payroll register. The payslip review records the register reference and dated cash, non-cash, exempt or excluded income, and APIT amounts. The rows must match the immutable opening exactly, fit its assessment-year dates, and have reviewed employment classifications. The annual calculations retain full decimal precision before formatting the worksheet. [IRD annual statement guide](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [IRD T-10 remuneration fields](https://www.ird.gov.lk/ta/Downloads/Forms_APIT_Doc/APIT_T10_2526_EST.pdf#page=1)

The annual review counts a repeated register payout once. A date shared with posted AutoERP payroll or conflicting register entries blocks worksheet download. The review adds the earlier remuneration, exempt income, and APIT under the applicable employment category, including the employer-paid benefit and corresponding tax. HR identity corrections or incompatible changes to reviewed employment dates reopen reconciliation. The T-10 issuance workflow continues to use its separate review of external remittances.

## Files changed

| Area | Files |
| --- | --- |
| Earlier payroll evidence and annual totals | `PayrollApitOpeningEvidence.php`, `PayrollApitCertificateEvidence.php`, `PayrollApitCertificateReview.php`, `PayrollApitAnnualReview.php`, `PayrollApitCertificateReviewController.php` |
| Payslip and annual review screens | `ApitExternalOpeningFields.tsx`, `ApitCertificateEmploymentEvidence.tsx`, `ApitAnnualReview.tsx`, `payrollTypes.ts`, `payrollApi.ts` |
| Regression coverage and guidance | `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The regression covers exact balances with fractional source amounts, primary and secondary APIT, supported benefit columns, repeat opening balances, duplicate dates, a known posted overlap, conflicting source selection, and stale employment classifications that restore the export block.
- SQLite and disposable MariaDB each passed 175 targeted HR, Payroll, Finance, migration, and tenant-isolation tests with 6,633 assertions.
- All 78 HR and Payroll frontend tests passed. TypeScript, scoped ESLint and PHP Pint, the production build, Markdown lint, and whitespace checks passed.
- Chrome recorded a synthetic earlier payout and checked the amount and payout count in the real annual review. Axe and width checks passed at 320 and 1,440 CSS pixels.

## Open verification

- This workflow requires an existing positive opening balance in posted AutoERP payroll. External payroll without that anchor, ambiguous zero-withholding cases, and distinct registers with overlapping payout dates still require reconciliation.
