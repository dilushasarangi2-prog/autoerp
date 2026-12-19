# Reconcile monthly employer APIT payments against IRD records

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The employer’s statement now retains one versioned payment review per legal employer and completed civil month. An authorized Payroll reviewer enters the actual regular and terminal APIT amounts, source references, and an explanation for differences. The review keeps the matched AutoERP amounts observed at the time. The statement displays actual and matched amounts independently so an external payment is included once in the amount confirmed for filing. Penalties and interest are excluded from the reviewed amounts. [IRD payment verification guide](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_e-Ser_Guide_Common_25_26.pdf#page=5) · [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3)

The database retains revisions and withdrawals. A changed matched amount or incomplete remittance coverage withholds the verified figure until Payroll reviews it again. A user with access to another branch can continue the same employer and month review when authorized to see its evidence. The CSV reserves separate columns for the verified amounts and leaves the verified year total blank until all twelve monthly reviews are current.

The new migration creates a single table with same-tenant foreign keys and unique revision constraints. Existing payroll and Finance entries stay in their original tables. Back up the new payment reviews before an operational rollback drops their table.

## Files changed

| Area | Files |
| --- | --- |
| Payment evidence | `2026_12_19_070001_create_payroll_apit_payment_reviews_table.php`, `PayrollApitPaymentReview.php`, `PayrollApitPaymentReviews.php` |
| API and reporting | `PayrollApitPaymentReviewController.php`, Payroll `Routes/api.php`, `PayrollApitStatement.php`, `PayrollTerminalBenefitStatement.php` |
| Statement and payment review | `ApitPaymentReconciliation.tsx`, `ApitStatementTotals.tsx`, `ApitAnnualReview.tsx`, `ApitAnnualEmployers.tsx`, `payrollApi.ts`, `payrollTypes.ts` |
| Regression and guidance | `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- A disposable SQLite database with existing employer and payroll records applied, rolled back, and reapplied the migration.
- The focused SQLite regression passed with 88 assertions. It covered the year boundary, open months, required discrepancy explanations, stale amounts, concurrent-version conflicts, withdrawal, history, annual totals, and branch and permission boundaries.
- The HR, Payroll, Finance, employee tax identity, tenant-isolation, and migration suite passed on SQLite and disposable MariaDB with 179 tests and 6,992 assertions on each engine. All 78 HR and Payroll frontend tests passed. TypeScript, Payroll ESLint, scoped Pint, Markdown lint for the three updated documents, `git diff --check`, and the Vite production build passed.
- In Chrome, Payroll recorded and withdrew a synthetic March payment review, checked the resulting CSV, and reopened the retained history. The form and history passed automated axe WCAG A and AA checks and had no horizontal overflow at 320 px and 1440 px. Keyboard focus moved into the form and returned to the review after saving.
