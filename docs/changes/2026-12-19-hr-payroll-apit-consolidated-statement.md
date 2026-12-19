# Reconcile terminal benefits in the employer APIT statement

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

**Statement totals** now brings regular payroll and terminal benefits together for the reviewed employer. It uses the same award evidence as the Schedule 02 worksheet to reconcile Part I and Part II. Part I includes a terminal-benefit employee count and combined remuneration and tax. The combined total leaves the employee count blank as shown on the IRD form. Reviewers with only payslip access continue to see the regular-payroll figures. [IRD annual employer statement](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_001_2025_2026_E.pdf) · [IRD reconciliation instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=4)

Terminal cash benefits use the documented award payment month. Non-cash benefits use the recorded posting date. The final Schedule 02 tax uses the documented remittance date. Coverage, stale employee reviews, and missing or split award payment months prompt a review before export. The annual review and Schedule 02 export use the same filing population for coverage and duplicates.

The statement groups actual matched terminal remittances by payment date. A remittance for a prior year's award can count in the current month's column G. A reversal removes the original remittance from these figures, while the terminal-benefit movement report retains both events. Columns D and G remain subject to reconciliation against dated IRD records and payments outside AutoERP. [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [IRD Schedule 02 field guide](https://www.ird.gov.lk/en/eServices/Lists/FilingReturns/Attachments/14/Quick_Guide_APIT_2021_V8.pdf#page=17)

## Files changed

| Area | Files |
| --- | --- |
| Annual statement and permissions | `PayrollApitStatement.php`, `PayrollApitAnnualReview.php`, `PayrollApitAnnualReviewController.php` |
| Terminal benefits and Schedule 02 | `PayrollTerminalBenefitStatement.php`, `PayrollTerminalBenefitAnnualReview.php`, `PayrollTerminalBenefitScheduleWorksheet.php` |
| Frontend | `ApitStatementTotals.tsx`, `ApitAnnualReview.tsx`, `payrollApi.ts`, `payrollTypes.ts` |
| Regression tests and guidance | `PayrollTerminalBenefitWorkflowTest.php`, `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The focused regression checks employer scope, payslip-only access, the Schedule 02 amount and month, the corresponding Part I and Part II totals, revision invalidation, a prior-year award with a current-year remittance, and reversal of the remittance.
- The targeted HR, Payroll, Finance, employee tax identity, tenant-isolation, and migration suite passed on SQLite and disposable MariaDB with 179 tests and 6,920 assertions on each engine. A MariaDB run interrupted by insufficient disk space passed after moving the synthetic browser fixture and reducing the test server's temporary tablespace. All 78 HR and Payroll frontend tests passed.
- TypeScript, scoped ESLint, scoped Pint, Markdown lint on the three updated documents, the Vite production build, and `git diff --check` passed. Repository-wide Markdown lint reports existing issues outside these documents.
- Chrome checked both payroll sources, the combined total, month switching, keyboard focus on return, and exact CSV values. The statement passed axe WCAG A and AA checks and had no horizontal overflow at 320 px and 1440 px.
