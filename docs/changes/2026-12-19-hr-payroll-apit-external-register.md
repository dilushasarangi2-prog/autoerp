# Include independently reviewed external payroll in the annual APIT worksheets

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

From a verified employer annual review, Payroll can select an employee in the paying workspace and record regular LKR payroll paid outside AutoERP. The workflow includes former employees with no AutoERP payslip for the assessment year. The dated entries use the reviewed employer, employee identity and employment classification, without requiring an opening balance or creating payroll or Finance transactions. The employment evidence history keeps each revision and the reason for removing a register. [IRD annual statement guidance](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3)

The annual review includes those employees and amounts in Schedules 01 and 03. It rechecks identity, overlaps with posted payslips, conflicting external registers, and workspace coverage before export. A T-10 with external earnings goes through the external certificate preparation workflow, which checks the current register's coverage and withholding figures.

## Files changed

| Area | Files |
| --- | --- |
| Payroll employment evidence and annual aggregation | `PayrollApitCertificateEvidenceRevision.php`, `PayrollApitCertificateEvidence.php`, `PayrollApitOpeningEvidence.php`, `PayrollApitAnnualReview.php`, `PayrollApitCertificateReview.php`, `PayrollApitCertificateIssuance.php` |
| API routes and request handling | Payroll `routes/api.php`, `PayrollApitCertificateReviewController.php` |
| Annual review and employee register | `ApitAnnualExternalRegister.tsx`, `ApitAnnualReview.tsx`, `ApitCertificateEmploymentEvidence.tsx`, `ApitExternalOpeningFields.tsx`, `EmployeePayslipPage.tsx`, `payrollApi.ts`, `payrollTypes.ts` |
| Tests and guidance | `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- Regression coverage includes a former employee with an external-only Schedule 03 row, future payout rejection, workspace restrictions, stale tax identity, overlapping payouts, T-10 register reconciliation, and removal with preserved evidence.
- The targeted HR, Payroll, Finance, tenant-isolation, and migration suite passed on SQLite and disposable MariaDB with 177 tests and 6,738 assertions on each engine.
- All 78 HR and Payroll frontend tests passed. TypeScript, Payroll ESLint, scoped Pint, and the Vite production build passed.
- Chrome created a former employee's register through the annual review and downloaded a Schedule 03 CSV containing the reconciled amounts. It then removed the register, displayed the correction reason and original reference in history, and refreshed the annual results. The editor restored keyboard focus on return and had no automated axe WCAG A or AA violations or horizontal overflow at 320 px and 1440 px.

## Open verification

- The employer and assessment year currently come from a verified AutoERP payment. An employer with a wholly external year still needs an independent annual filing entry point. The workflow to edit an external-only register from its original workspace after an employee transfers also needs review.
