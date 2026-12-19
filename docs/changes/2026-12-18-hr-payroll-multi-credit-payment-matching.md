# Match split-funded Finance journals to terminal benefits

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

Payroll users can match an eligible posted Finance debit from a journal with several bank or cash credits. The lookup shows the debit line number so users can tell apart multiple debits in the same journal. Users select the bank or cash credit supported by their payment evidence, see its remaining amount, and can identify the selected line in payment history. The sole eligible credit is selected automatically.

Payroll checks the remaining posted amount on both lines while holding the Finance journal lock. Every active match against either line counts toward its limit, including matches from another assessment. Removing an association releases the matching capacity on its original lines and retains the correction in payment history. The existing match records already store both journal line IDs and support this workflow without a schema change. The original journal remains posted.

## Files changed

| Files | Change |
| --- | --- |
| `PayrollTerminalBenefitFinanceMatches.php`, `PayrollTerminalBenefitPaymentService.php` | Identify eligible funding credits, enforce the capacity of both lines, and distinguish allocations by their debit and credit. |
| `PayrollTerminalBenefitMatchRequest.php`, `PayrollTerminalBenefitPaymentMatch.php`, `PayrollTerminalBenefitController.php` | Accept an explicit funding credit and expose its line number in payment history. |
| `TerminalBenefitPayments.tsx`, `payrollTypes.ts` | Distinguish debit lines in the lookup, provide the funding credit selector, and display the selected credit in history. |
| `PayrollTerminalBenefitWorkflowTest.php` | Verify invalid funding selections, shared credit capacity, allocations across assessments, and balance restoration on removal. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document the split-funded journal workflow and remaining audit items. |

## Verification

- The full UTC SQLite suite passed with 1,812 tests and 20,433 assertions. The focused workflow passed after the debit line label was added, with one test and 195 assertions.
- The disposable MariaDB 10.4.32 Finance, Payroll, and schema suite passed with 130 tests and 4,738 assertions. The final focused workflow passed with one test and 195 assertions.
- In Chrome, one posted debit was matched against LKR 9,000.00 of bank funding and LKR 8,000.00 of cash funding. Removing the bank match reopened LKR 9,000.00 of the payable and restored the bank credit's capacity. A readback confirmed the cash allocation remained active, the original journal stayed posted, and the matches and removal created no journals. Scoped axe WCAG A/AA and horizontal overflow checks passed at 320 and 1,440 CSS pixels.
- The HR, Payroll, and route entitlement Vitest suite passed with 89 tests in 11 files. TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.

Awards with insufficient cash, non-cash-only awards, and ETF or other payer assessments remain open in the wider HR audit.
