# Allocate a Finance funding receipt across terminal-benefit awards

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

Payroll can apply part of a posted Finance funding receipt to a terminal-benefit award. The picker shows how much is available, and the operator can specify the amount used for the employee. The selected amounts must cover the assessed retention shortfall exactly. History records the amount applied from each receipt. The existing full-receipt request formats remain available.

The write locks the receipt journals in ID order and checks their capacity with decimal arithmetic. Capacity uses the largest balance already allocated on the retention date or any later business date. This preserves money already applied to a later award when a user records an earlier one. Each award reversal restores its allocated amount on its reversal date. Finance can reverse a receipt once all linked awards have been reversed and the receipt reversal date is on or after the latest award reversal. The original receipt and clearing lines retain the evidence without a schema change.

The workflow uses a posted receipt with one funding liability credit. Employer-funded shortfalls, recovery after tax payment, and assessment of ETF or other payer benefits remain open.

## Files changed

| Files | Change |
| --- | --- |
| `PayrollTerminalBenefitFunding.php`, `PayrollTerminalBenefitService.php`, `PayrollTerminalBenefitJournalService.php` | Calculate receipt capacity by date, validate allocations under the receipt locks, and post the applied amounts. |
| `PayrollTerminalBenefitController.php`, `PayrollTerminalBenefitTransitionRequest.php` | Accept an explicit amount per receipt and expose it in history. |
| `TerminalBenefitDetail.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Show availability, allow an applied amount to be edited, and display each applied amount in assessment history. |
| `PayrollTerminalBenefitWorkflowTest.php` | Verify backdated capacity, exact totals, reversal chronology, shared allocations, and existing full-receipt requests. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Describe shared receipt allocation and document the remaining funding cases. |

## Verification

- The full UTC SQLite suite passed with 1,812 tests and 20,613 assertions. The focused workflow passed with 1 test and 373 assertions.
- The Finance, Payroll, and schema suite on disposable MariaDB 10.4.32 passed with 130 tests and 4,918 assertions.
- Chrome verified entry of an explicit allocation, feedback for an amount above capacity, and a second award using the remaining LKR 28,000 from a receipt that had already funded LKR 72,000. Database readback verified both balanced award journals, exact source-line amounts, and the original posted receipts. Scoped axe WCAG A/AA and horizontal overflow checks passed at 320 and 1,440 CSS pixels.
- The HR, Payroll, and route entitlement Vitest suite passed with 90 tests across 11 files. TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
