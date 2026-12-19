# Open annual APIT review from verified employer records

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

Payroll can now open an annual review for a legal employer and assessment year using a verified employer source even if the year has no paid AutoERP payslips. The annual review uses the same rules for payment coverage across accessible workspaces, employee identity, overlapping payouts, and Schedules 01 and 03. The employer confirmation and external payout register record evidence for filing. [IRD annual statement guidance](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3)

Employer confirmations are scoped to the paying workspace, TIN, and assessment year. Only staff with employer confirmation access can record or amend them. Each revision retains the reviewer, source reference, and original employer particulars. Withdrawing a confirmation requires a recorded reason and prior reconciliation of its workspace's active external registers. Each standalone register review retains the employer revision used. The annual result can reopen an existing external register from its original paying workspace after the employee moves.

## Files changed

| Area | Files |
| --- | --- |
| Employer confirmation persistence | `ApitEmployerYear.php`, `PayrollApitAnnualEmployerRevision.php`, `2026_12_19_060001_create_payroll_apit_annual_employer_revisions_table.php`, `PayrollApitAnnualEmployer.php` |
| Annual and employee evidence services | `PayrollApitAnnualReview.php`, `PayrollApitCertificateEvidence.php`, `PayrollApitOpeningEvidence.php`, `PayrollApitCertificateReview.php` |
| Payroll HTTP | `PayrollApitAnnualEmployerController.php`, `PayrollApitAnnualReviewController.php`, `PayrollApitCertificateReviewController.php`, Payroll `Routes/api.php` |
| Frontend | `ApitAnnualEmployers.tsx`, `ApitAnnualExternalRegister.tsx`, `ApitAnnualReview.tsx`, `ApitCertificateEmploymentEvidence.tsx`, `ApitCertificateReview.tsx`, `EmployeePayslipPage.tsx`, `endpoints.ts`, `payrollApi.ts`, `payrollTypes.ts` |
| Regression and guidance | `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The new regression covers a year without posted AutoERP payroll, a Schedule 01 worksheet from external records, cross-workspace denial, stale employer revisions, correction history, withdrawal, and historical register access after an employee transfer.
- The targeted HR, Payroll, Finance, employee tax identity, tenant-isolation, and migration suite passed on SQLite and disposable MariaDB with 178 tests and 6,798 assertions on each engine.
- A disposable SQLite rehearsal applied, rolled back, and reapplied the new table migration. Counts stayed at four employees, three payslips, one Finance journal, and five employee evidence revisions throughout the rehearsal.
- Chrome verified employer confirmation, keyboard selection of an employee, register entry, Schedule 03 CSV values, focus restoration, and employer history. The confirmation dialog had no automated axe WCAG A or AA violations or horizontal overflow at 320 px and 1440 px. The register editor passed the same checks at 320 px.
- All 78 HR and Payroll frontend tests passed. TypeScript, scoped ESLint with zero warnings, Pint, Markdown lint, and the Vite production build passed.

## Open verification

- External T-10 preparation still checks the issuing workspace's current legal profile. Issuance for a historical payer with a different TIN requires a verified employer address and evidence of authority to issue the certificate.
