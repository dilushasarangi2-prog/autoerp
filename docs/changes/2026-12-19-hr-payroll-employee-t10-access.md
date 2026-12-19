# Share signed T-10 certificates with employees

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

Payroll can share an issued certificate with the employee’s active linked sign-in account. The account menu opens **My tax certificates**, where the employee can download the private PDF and confirm receipt without Payroll staff permissions or membership in the original paying workspace. The server checks the publication and the current account link each time. Replacing or removing the link ends the former account’s access, and a new account needs its own publication. Earlier published certificates are labeled superseded and remain available to their linked recipient. [OWASP authorization guidance](https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html)

The register distinguishes sharing from the employee’s explicit acknowledgement. Confirmation records the receipt in the issuing workspace’s timezone and records secure digital delivery when no earlier delivery exists. Payroll can still record external delivery for employees without portal access. Publication keeps the signed PDF and the certificate’s original source evidence intact. [Electronic Transactions Act, section 13](https://documents.gov.lk/view/acts/2006/5/19-2006_E.pdf#page=9) · [Inland Revenue (Amendment) Act No. 11 of 2026, section 15](https://www.ird.gov.lk/en/publications/Acts_Income%20Tax_2017/IR_Act_No_11-2026_E.pdf#page=15)

The deployment adds one table for publications and acknowledgements, with tenant-qualified foreign keys and uniqueness for each signed certificate and recipient. Apply the new module migration alongside the application deployment. For an existing installation, take a backup before any rollback that would remove recorded publications.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_19_020001_create_payroll_apit_certificate_publications_table.php`, `PayrollApitCertificatePublication.php`, `PayrollApitCertificate.php` | Preserve the publishing actor, exact recipient and one-time acknowledgement. |
| `PayrollApitCertificatePortal.php`, `PayrollApitCertificateIssuance.php` | Enforce account ownership on reads and writes, retain acknowledged delivery, and share the private PDF response. |
| `PayrollApitCertificatePortalController.php`, `PayrollApitCertificateIssuanceController.php`, `app/Modules/Payroll/Routes/api.php` | Expose employee-only actions and staff publication in the issuing workspace. |
| `MyTaxCertificatesPage.tsx`, `IssuedApitCertificates.tsx`, `payrollApi.ts`, `payrollTypes.ts`, `endpoints.ts` | Add the staff confirmation and employee certificate screens. |
| `AppHeader.tsx`, `router.tsx`, `routePaths.ts`, `hrRouteEntitlements.ts` | Expose the tenant’s account-menu link when HR is enabled. |
| `PayrollApitRemittanceWorkflowTest.php`, `MyTaxCertificatesPage.test.tsx`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Verify the workflows and document the changes. |

## Verification

- The focused SQLite APIT and architecture suite passed with 16 tests and 394 assertions. It checked duplicate requests, account ownership without access to the paying workspace, private download byte equality, replacement and relinking, and preservation of recorded postal delivery after an employee acknowledgement.
- The HR, Payroll, Finance, and architecture suite passed on a fresh disposable MariaDB 10.4 database with 152 tests and 5,664 assertions. The fresh run isolated temporary files from the Windows system drive after earlier local runs encountered disk and memory limits.
- A disposable SQLite migration rehearsal applied, rolled back, and reapplied the publication migration. Database integrity and foreign keys passed. Exact saved rows matched for one signed certificate, 29 employees, 41 payslips, and 34 pay runs.
- The focused HR, Payroll, account-menu and route-entitlement frontend suite passed with 99 tests in 15 files. TypeScript, repository-wide ESLint, the production build, scoped PHP Pint, scoped Markdown lint, and `git diff --check` passed.
- Chrome verified Payroll publication and delivery status, the unrelated account’s empty register, the employee’s byte-exact private download, and receipt confirmation and restored keyboard focus. The issuer dialog passed scoped axe checks at 1,440 CSS pixels. The employee page passed scoped axe and layout checks at 320 and 1,440 CSS pixels.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
