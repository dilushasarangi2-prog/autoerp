# Check Schedule 02 duplicates and settlement evidence

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The Schedule 02 workbook requests unique pay-sheet serials and employee identifiers. The annual statement guide calls for one annual statement covering the employer's branches. It also distinguishes tax retained from payments remitted to IRD and sets a 90-day cutoff for unresolved tax liabilities. [IRD annual statement guide](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [IRD Schedule 02 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm)

The employer-focused review checks duplicates across every page of accessible, active awards with current Schedule 02 evidence for the same verified employer. It reports the affected field and award count. Matching ignores letter case and preserves leading zeros. The response omits the employee identifiers and pay-sheet serials used for comparison. The existing coverage warnings identify awards the user cannot inspect or whose paying employer still needs review.

The selected-year review now picks up employee releases and tax remittances recorded in that year, including when the initial award and termination belong to an earlier year. It shows actual retention-release dates and flags cross-year amounts, split remittances, outstanding employee cash or IRD tax, and unresolved retention. Reversed transfers are excluded from current date evidence. The checks support manual reconciliation. Automatic filing still depends on an established treatment for unresolved, split, and cross-year rows.

## Files changed

| Files | Change |
| --- | --- |
| `PayrollTerminalBenefitScheduleChecks.php`, `PayrollTerminalBenefitAnnualReview.php` | Check duplicate fields across employer review pages and surface unpaid amounts and relevant payment dates. |
| `TerminalBenefitAnnualReview.tsx`, `payrollTypes.ts` | Display employer duplicate counts and row-level settlement checks. |
| `PayrollTerminalBenefitWorkflowTest.php`, `PayrollTerminalBenefitsPage.test.tsx` | Verify scope, payment chronology, masked responses, and review interactions. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Explain the checks and record the remaining filing decisions. |

## Verification

- The HR, Payroll, Finance, tax-identity, migration, and tenant-isolation suites passed on SQLite and on disposable MariaDB. Each engine ran 173 tests with 6,278 assertions.
- Fifteen frontend test files passed with 102 tests. TypeScript, Payroll ESLint, the production build, and Pint on the changed PHP files passed.
- Chrome and axe passed at 320 and 1,440 CSS pixels. The browser exercised keyboard entry to employer review, duplicate warnings on both synthetic awards, masked response data, and focus restoration when closing the review.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
