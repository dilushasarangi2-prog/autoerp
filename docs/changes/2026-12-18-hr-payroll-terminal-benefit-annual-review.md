# Review annual terminal-benefit evidence and remittances

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

The **Annual review** action on Terminal benefits shows monthly and annual cash transfers to employees, posted non-cash values, retention, and actual IRD remittances for 2025/2026 or 2026/2027. The report uses civil business dates across the reviewer's authorized active workspaces. Reversals appear in their accounting month. Removing an incorrect Finance match removes it from the original payment month because the correction did not move cash.

The paginated **Assessment evidence** view follows employees' termination dates and shows their current payables, remittances, and recorded resolution evidence. The list includes unresolved records and highlights expiry or late direction evidence for review. Monthly cash figures can include earlier awards paid in the selected year. The annual statement guide and official workbook distinguish original amounts retained, final tax figures, payment dates, direction details, and employee identifiers. A filing-ready schedule still needs the direction issue date, verified identity fields, a payment-date rule for instalments, and coverage of every branch belonging to the legal employer. [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [IRD Schedule 02 template](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm)

## Files changed

| Files | Change |
| --- | --- |
| `PayrollTerminalBenefitAnnualReview.php`, `PayrollTerminalBenefit.php` | Read dated payment movements and assessment evidence from the owning payroll records. |
| `PayrollTerminalBenefitAnnualReviewController.php`, Payroll `Routes/api.php` | Serve bounded review views with payroll permission and established workspace access. |
| `TerminalBenefitAnnualReview.tsx`, `PayrollTerminalBenefitsPage.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Present period selection, month and year totals, assessment evidence, and loading and retry states. |
| `PayrollTerminalBenefitWorkflowTest.php` | Verify period boundaries, payment and remittance totals, correction treatment, and authorized workspace coverage. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document the review workflow and remaining filing evidence. |

## Verification

- The full UTC SQLite suite passed with 1,812 tests and 20,669 assertions. The focused workflow passed with 1 test and 427 assertions. The Finance, Payroll, and schema suite on disposable MariaDB 10.4.32 passed with 130 tests and 4,974 assertions.
- The HR, Payroll, and route entitlement Vitest suite passed with 90 tests in 11 files. TypeScript, scoped ESLint, and the production build passed.
- Chrome verified period switching, the monthly and assessment views, and separate December 2026 amounts of LKR 150,000 retained and LKR 50,000 remitted in the test data. Scoped axe WCAG A/AA and page width checks passed at 320 and 1,440 CSS pixels.
- Scoped PHP Pint, Markdown lint, and `git diff --check` passed.
