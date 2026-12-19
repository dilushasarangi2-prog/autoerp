# Preserve the legal employer for posted payroll

## Outcome

The APIT certificate review previously read the paying workspace's live legal profile. Changing the profile could change the apparent employer for an earlier payment. Section 87 assigns certification to the legal withholding agent. The T-10 identifies that agent by its legal name, address, and TIN. [Inland Revenue Act, section 87](https://www.ird.gov.lk/ta/publications/Acts_Income%20Tax_2017/IRA_Cons_Act_-_2025_Changes.pdf#page=91) · [Inland Revenue (Amendment) Act No. 11 of 2026, section 15](https://www.ird.gov.lk/en/publications/Acts_Income%20Tax_2017/IR_Act_No_11-2026_E.pdf#page=15) · [Amended IRD T-10](https://www.ird.gov.lk/en/Downloads/Forms_APIT_Doc/APIT_T10_2526_AMD_EST.pdf)

Payroll now retains the complete legal profile it observed when posting a pay run. It records the payroll payout date and the workspace business date when it observed the profile. The posting-date profile supports attribution when those dates agree. Backdated payments and older records without a profile require reviewer confirmation against original records. The review keeps the original certificate evidence encrypted and appends corrections under the paid run's lock. It checks the original posted LKR journal and the reviewer's expected version.

A certificate review anchored to a verified payment aggregates confirmed payroll for the same legal TIN across the user's accessible workspaces. It keeps known different employers and unverified payments out of those totals. Workspace totals remain available provisionally when the selected payment needs verification. Employment evidence is still checked per workspace and payout date, with a prompt when the source payroll uses multiple pay-sheet serials. The review masks TINs and links local source payouts so the reviewer can resolve historical evidence.

The migration adds one table. Apply the normal module migrations and synchronize permissions with `php artisan tenant:permissions:sync`. Custom roles that confirm the employer need `payroll.apit-certificates.employer.confirm`. Official signing and delivery, payer evidence for payments with no paying workspace, and proof of complete coverage across workspaces outside the reviewer's access remain open.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_18_130001_create_payroll_pay_run_employer_revisions_table.php`, `ApitEmployerEvidenceSource.php`, `PayrollPayRunEmployerRevision.php`, `PayrollPayRun.php` | Store immutable, tenant-qualified paying employer evidence and distinguish a recorded profile from reviewed evidence. |
| `PayRunExecutionService.php`, `PayrollPayRunEmployerEvidence.php`, `PayrollApitCertificateEvidence.php`, `PayrollApitCertificateReview.php` | Capture employer evidence atomically, validate the original journal, and reconcile verified payer totals and employment coverage. |
| `PayrollApitCertificateReviewController.php`, `PayrollAuthorizationService.php`, `app/Modules/Payroll/Routes/api.php` | Protect confirmation and history, and expose masked review data. |
| `ApitCertificateEmployerEvidence.tsx`, `ApitCertificateReview.tsx`, `EmployeePayslipPage.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Show the payer and its history, confirm older payouts, and identify included and excluded source records. |
| `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Exercise and document retained payroll employer evidence and authorized aggregation. |

## Verification

- The full UTC SQLite suite passed with 1,820 tests and 21,094 assertions.
- Disposable MariaDB 10.4.32 passed 150 tests and 5,533 assertions across HR, Payroll, Finance, schema, and tenant isolation.
- The new SQLite integration regression passed with 49 assertions. It posted actual Finance journals across three workspaces, changed the original workspace's legal profile, and confirmed the posted TIN remained frozen. It verified scope boundaries, provisional backdated evidence, separation of different employers, stale edits, encrypted storage, and retained corrected evidence.
- The migration applied, rolled back, and reapplied on a copy of an existing SQLite database. The rehearsal preserved all 41 payslips, 34 pay runs, 2 employment evidence revisions, and 4 employee tax identity revisions. SQLite foreign key and database integrity checks passed.
- The HR, Payroll, route-entitlement, and shared dialog Vitest suite passed with 95 tests in 13 files. TypeScript, repository-wide ESLint, scoped PHP Pint, the production build, Markdown lint, and `git diff --check` passed.
- Chrome verified provisional and confirmed totals, masked payer evidence, source navigation, and keyboard focus restoration. The payer form passed scoped axe and layout checks at 320 and 1,440 CSS pixels.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
