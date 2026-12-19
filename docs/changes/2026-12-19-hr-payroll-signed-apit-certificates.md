# Record signed APIT certificates and evidence of delivery

## Outcome

The review previously showed the reconciled payroll figures without preserving an issued certificate or when it was served. Section 87 requires a certificate in the prescribed form. The general deadline is April 30 following the assessment year, with a 30-day deadline when employment ceases during the year. The 2026 amendment requires delivery free of charge. [Inland Revenue Act, section 87](https://www.ird.gov.lk/en/publications/Acts_Income%20Tax_2017/IRA_Cons_Act_-_2025_Changes.pdf#page=91) · [Inland Revenue (Amendment) Act No. 11 of 2026, section 15](https://www.ird.gov.lk/en/publications/Acts_Income%20Tax_2017/IR_Act_No_11-2026_E.pdf#page=15) · [IRD forms register](https://www.ird.gov.lk/en/Downloads/SitePages/Forms.aspx)

Payroll now prepares a signing worksheet from verified payer, identity, employment, and payroll evidence. Preparation checks for relevant payments across tenant workspaces, and returns a coverage error if a payment is unverified or the issuer lacks access. It includes the remittances recorded through the signing date and distinguishes them from deductions. The issued record retains the exact figures and source references for audit. The issuer chooses the prescribed form for the assessment year and confirms that the signed PDF matches the worksheet. AutoERP checks the worksheet again before it attaches the file.

The issued certificate register stores each signed PDF privately and retains earlier certificates when a correction supersedes them. The register records actual delivery once with its date, method and source reference, independently of when the documentation was entered. Issuers can still retrieve certificates from the register if an original payslip later becomes unavailable. Signing takes place outside AutoERP, with the issuer attesting to the signed file. Employee self-service delivery and preparation without a paid source payslip remain open.

The deployment adds one table. Apply the module migrations and synchronize permissions with `php artisan tenant:permissions:sync`. Grant `payroll.apit-certificates.issue` to custom issuer roles that already have APIT review and Payroll or payslip view access.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_19_010001_create_payroll_apit_certificates_table.php`, `PayrollApitCertificate.php`, `ApitCertificateDeliveryMethod.php` | Retain the signed PDF reference, encrypted worksheet, replacement lineage, and actual delivery evidence. |
| `PayrollApitCertificateReview.php`, `PayrollApitCertificateIssuance.php` | Reconcile evidence for issuance, enforce coverage, snapshot and validate source facts, and protect recorded certificates. |
| `PayrollApitCertificateIssuanceController.php`, `PayrollAuthorizationService.php`, `app/Modules/Payroll/Routes/api.php` | Authorize worksheet preparation, PDF upload and download, and delivery recording. |
| `ApitCertificateIssuance.tsx`, `IssuedApitCertificates.tsx`, `ApitCertificateReview.tsx`, `EmployeePayslipPage.tsx`, `payrollApi.ts`, `payrollTypes.ts`, `endpoints.ts` | Add the signing worksheet, file upload, private history, and delivery form. |
| `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Verify and document issuance, delivery, correction, and access boundaries. |

## Verification

- The full UTC SQLite suite passed with 1,821 tests and 21,157 assertions before the MariaDB timestamp portability fix. The focused SQLite suite passed again after that fix.
- The focused APIT workflow, migration baseline, historical retention, and tenant architecture suite passed on SQLite with 15 tests and 330 assertions. It checked incomplete workspace coverage, exact worksheet values and dates, PDF storage and retrieval, duplicate prevention, delivery, supersession, and source-value retention after a correction.
- The initial strict MariaDB run rejected the required creation timestamp. An explicit current-timestamp default fixed the migration while preserving a required, server-owned recording timestamp. The HR, Payroll, Finance, and architecture MariaDB suite then passed with 151 tests and 5,596 assertions.
- The disposable SQLite migration rehearsal applied, rolled back, and reapplied the migration. It checked the explicit creation timestamp default, foreign keys, database integrity, and unchanged contents for 41 payslips, 34 pay runs, 2 employer evidence revisions, and 4 employee tax identity revisions.
- The HR, Payroll, access-entitlement, and shared dialog frontend suite passed with 95 tests in 13 files. TypeScript, repository-wide ESLint, scoped PHP Pint, the production build, scoped Markdown lint, and `git diff --check` passed.
- Chrome verified the worksheet, private upload and download of a synthetic PDF, actual delivery recording, and restored keyboard focus. The downloaded bytes matched the uploaded PDF. Scoped axe and layout checks passed at 320 and 1,440 CSS pixels.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
