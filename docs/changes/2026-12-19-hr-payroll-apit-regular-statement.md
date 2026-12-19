# Reconcile regular payroll against the annual APIT statement

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The annual employer review now has **Statement totals** for the regular-payroll figures in Parts I and II. It derives the annual employee counts, gross remuneration and deductions from the same reviewed population as Schedules 01 and 03. The 2025/2026 primary bands use the thresholds published in the employer form. [IRD annual employer statement](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_001_2025_2026_E.pdf)

Monthly payroll figures follow the actual payout dates. For an employee included in Schedule 01, the monthly figures use changes in cumulative rounded amounts so the year total agrees with the exported employee figures to the cent. Matched regular APIT remittances follow their actual payment dates, including payments against payroll from an earlier assessment year. A removed match drops out of the remittance evidence. [IRD reconciliation guide](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=2)

The regular payroll report flags incomplete payroll coverage, unresolved employee checks, and mixed employment classifications, and blocks export while those checks remain. It identifies matched remittances as evidence for reconciling column D against actual IRD payments. Historical T-10 remittances are cumulative through signing. Column D still requires dated IRD receipts for remittances outside AutoERP. Terminal-benefit figures remain in the separate Schedule 02 review.

## Files changed

| Area | Files |
| --- | --- |
| Regular statement calculation and employer evidence | `PayrollApitRegularStatement.php`, `PayrollApitAnnualReview.php`, `PayrollPayRunEmployerEvidence.php` |
| Routes and downloads | `PayrollApitAnnualReviewController.php`, Payroll `Routes/api.php` |
| Frontend | `ApitRegularStatement.tsx`, `ApitAnnualReview.tsx`, `payrollApi.ts`, `payrollTypes.ts` |
| Regression tests and guidance | `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The focused regression covers multi-month external earnings at six-decimal precision, matching employee and statement totals, mixed employment checks, employer scope, and a March liability matched to an April remittance and then removed.
- The targeted HR, Payroll, Finance, employee tax identity, tenant-isolation, and migration suite passed on SQLite and disposable MariaDB with 179 tests and 6,884 assertions on each engine.
- All 78 HR and Payroll frontend tests passed. TypeScript, scoped ESLint with zero warnings, scoped Pint, Markdown lint, and the Vite production build passed.
- Chrome verified the month selector, primary employment band, keyboard focus on return, and the exact amounts in the reconciliation CSV. The totals panel passed the automated axe WCAG A and AA checks and had no horizontal overflow at 320 px and 1440 px.
