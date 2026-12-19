# Record T-10 tax identity exceptions

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The amended T-10 asks for an employee TIN when the employee is required to obtain one. The December 2026 registration Gazette identifies mandatory categories that require an individual review. The annual Schedule 01 filing has its own IRD requirement for a valid TIN on every employee record from 2025/2026. [Amended T-10 form](https://www.ird.gov.lk/en/Downloads/Forms_APIT_Doc/APIT_T10_2526_AMD_EST.pdf#page=1) · [December 2026 registration Gazette](https://www.treasury.gov.lk/api/file/52d6f0c5-a195-4b64-9ebf-893908a83ebd) · [IRD Schedule 01 notice](https://www.ird.gov.lk/en/Lists/Latest%20News%20%20Notices/Attachments/764/SEC_PN_APIT_2026-01_E.pdf)

Authorized HR staff can record a reviewed exception for one assessment year with a documented basis and evidence reference. Both certificate paths check that the review matches the assessment year and that all APIT amounts on the certificate are zero. The form names an NIC field. For a reviewed passport, the worksheet identifies the document and requires a reference to the IRD's instructions for the case. The signing worksheet and encrypted issuance snapshot retain the applicable evidence. Changing the passport reference invalidates the prepared worksheet. Existing identity history and signed certificates remain available through their established permissions. This change uses the existing encrypted records and requires no schema migration. [Amended T-10 form](https://www.ird.gov.lk/en/Downloads/Forms_APIT_Doc/APIT_T10_2526_AMD_EST.pdf#page=1)

## Files changed

| Files | Change |
| --- | --- |
| `EmployeeTaxIdentityRequest.php`, `EmployeeTaxIdentityController.php`, `EmployeeTaxIdentity.tsx`, `hrTypes.ts` | Record and validate the basis and year of a TIN exception and retain it in authorized history. |
| `PayrollApitCertificateIssuanceController.php`, `PayrollApitCertificateIssuance.php`, `PayrollApitCertificateReview.php` | Verify identity evidence on both paths and bind it to the signed certificate. |
| `ApitCertificateIssuance.tsx`, `ApitCertificateReview.tsx`, `payrollTypes.ts` | Guide staff through the passport instructions and present the reviewed registration status. |
| `EmployeeTaxIdentityTest.php`, `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Cover and document the entry, preparation, and issuance checks. |

## Verification

- The HR, Payroll, Finance, and architecture suite passed on SQLite and disposable MariaDB with 173 tests and 6,032 assertions on each engine. The suite covered incomplete or contradictory registration reviews, a mismatched year, positive APIT without a TIN, and stale passport evidence at upload.
- An isolated browser rehearsal saved and masked a same-year exception, opened the authorized review history, and checked that an external worksheet required the passport instruction. It recorded a synthetic signed certificate and downloaded the exact PDF bytes. Keyboard controls and scoped axe and layout checks passed across the reviewed forms, history, and worksheet at 320 or 1,440 CSS pixels.
- The focused frontend suite passed with 99 tests across 15 files. TypeScript, repository-wide ESLint, the production build, scoped PHP Pint, scoped Markdown lint, and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
