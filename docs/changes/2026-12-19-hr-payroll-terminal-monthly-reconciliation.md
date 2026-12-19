# Reconcile monthly terminal-benefit movements by employer

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The IRD annual statement asks for benefits paid, tax deducted, and remittances by month. AutoERP's monthly review combined all accessible employers even after an employer was selected in assessment evidence. It showed the original retention and actual remittance but omitted the amount made payable at resolution. [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [IRD Table 03](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%203/04.%20APIT_2526_Table_03_Text.pdf#page=2)

Monthly totals now keep the employer filter across review views and show a warning for inaccessible or unverified awards with financial activity in the selected period. The report shows amounts made payable to IRD in the resolution month and amounts actually remitted in the payment month. A reversal uses the exact original resolution amount in the reversal month. Retention paid back to employees is identified within cash paid. On a narrow screen, the year summary and individual months fit in a single list of figures. Assessment evidence now includes dated resolution and reversal activity, so an older award with a current-year resolution can still be found before any settlement has occurred.

The report uses the AutoERP business dates and documents its accounting basis. Confirm the filing treatment for unresolved, cross-year, and split payments before completing the annual statement.

## Files changed

| Area | Files |
| --- | --- |
| Payroll movements and employer coverage | `PayrollTerminalBenefitAnnualReview.php`, `PayrollTerminalBenefitAnnualReviewController.php` |
| Payroll review | `TerminalBenefitAnnualReview.tsx`, `payrollApi.ts`, `payrollTypes.ts` |
| Verification and workflow guidance | `PayrollTerminalBenefitWorkflowTest.php`, `PayrollTerminalBenefitsPage.test.tsx`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The full SQLite suite passed 1,823 tests with 21,638 assertions using the suite's UTC and USD defaults. The isolated rerun cleared the workstation-default assertion failure and the concurrent run's Windows paging failure.
- The focused SQLite terminal-benefit lifecycle test passed with 756 assertions. The HR, Payroll, Finance, migration, and tenant-isolation selection passed on disposable MariaDB with 173 tests and 6,349 assertions.
- The lifecycle test verified the employer filter across branches, a March retention resolved in April, the recorded remittances and release, a May reversal, and the replacement direction.
- The full frontend run passed 891 tests in 194 files. The six review component tests passed again after the responsive layout change. TypeScript, repository-wide ESLint, scoped PHP Pint, and the production build passed.
- Chrome verified the employer's own amounts, clearing the filter, and keyboard month selection on synthetic records. Scoped axe checks passed at 320 and 1,440 CSS pixels.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
