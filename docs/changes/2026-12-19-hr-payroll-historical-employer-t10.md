# Issue T-10 certificates from verified historical payroll

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

Authorized Payroll staff can prepare a T-10 from an annual employer review containing a verified employer address and certificate authority reference. The worksheet derives employer particulars, employee identity, pay-sheet serial, classification, and external amounts from reviewed records. The issuing workspace stays linked to the historical employer even after its legal profile changes or the employee transfers. [IRD employer certificate form](https://www.ird.gov.lk/ta/Downloads/Forms_APIT_Doc/APIT_T10_2526_EST.pdf#page=1)

The workflow validates access to related payroll, overlapping payouts, current identity, service dates, and remittance or arrears-credit evidence. Recording the signed PDF rechecks the worksheet and retains the exact employer review and register revisions used at issue.

## Files changed

| Area | Files |
| --- | --- |
| Employer and certificate services | `PayrollApitAnnualEmployer.php`, `PayrollApitCertificateIssuance.php` |
| Requests and routes | `PayrollApitAnnualEmployerController.php`, `PayrollApitCertificateIssuanceController.php`, Payroll `Routes/api.php` |
| Frontend | `ApitAnnualEmployers.tsx`, `ApitAnnualReview.tsx`, `ApitCertificateIssuance.tsx`, `HistoricalApitCertificate.tsx`, `EmployeePayslipPage.tsx`, `payrollApi.ts`, `payrollTypes.ts` |
| Tests and guidance | `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The integration regression covers a missing or unverified authorization, a historical employer with a different TIN and address, preparation after employee transfer, remittance and arrears-credit checks, stale worksheet rejection, signed upload, and unchanged PDF retrieval after withdrawal of the employer review.
- The HR, Payroll, Finance, employee tax identity, tenant-isolation, and migration suite passed on SQLite and disposable MariaDB with 178 tests and 6,837 assertions on each engine.
- All 78 HR and Payroll frontend tests passed. TypeScript, scoped ESLint with zero warnings, scoped Pint, Markdown lint, and the Vite production build passed.
- Chrome verified the original employer and exact reviewed amount on the worksheet, signed fixture upload, and byte-for-byte PDF retrieval from the certificate register. The preparation dialog passed automated axe WCAG A and AA checks at 320 px and 1440 px without horizontal overflow.
