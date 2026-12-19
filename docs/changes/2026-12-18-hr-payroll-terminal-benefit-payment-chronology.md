# Use actual dates for terminal-benefit payments and reversals

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

Payroll can record a completed transfer on its business date when the amount fits the payable on that date and through all later payments. Recording and matching both check the running total on each business date.

A recorded payment can be reversed on or after its own payment date even when other payments occurred later. Finance continues to validate the posting or reversal period. Reversing a payable still requires correction of its active payments and matches. The reversal date is checked against accounting events and posted payment journals. Removing an incorrect association keeps its own audit date and remains separate from those accounting dates.

The payment form explains which date to enter and reports when a backdated amount would overpay the liability.

## Files changed

| Files | Change |
| --- | --- |
| `PayrollTerminalBenefitPaymentService.php` | Share the dated settlement balance check and date cash reversals against their original transfer. |
| `PayrollTerminalBenefitService.php` | Read civil dates through model casts and use journal-bearing payment records in payable reversal chronology. |
| `TerminalBenefitPayments.tsx` | Explain actual transfer and reversal dates in the payment forms. |
| `PayrollTerminalBenefitWorkflowTest.php` | Verify rejection of a one-cent overpayment, acceptance of an earlier transfer and reversal, and chronology after removing an incorrect Finance match. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document the payment date and audit treatment. |

## Verification

- The full UTC SQLite suite passed with 1,812 tests and 20,639 assertions. The focused workflow passed with 1 test and 399 assertions. Scoped PHP Pint, Markdown lint, and `git diff --check` passed.
- The Finance, Payroll, and schema suite on disposable MariaDB 10.4.32 passed with 130 tests and 4,944 assertions.
- Chrome rejected a one-cent overpayment, accepted the earlier LKR 300 transfer, and reversed it on its original date. Database readback confirmed the three journal dates, reversal linkage, and the later LKR 700 transfer still posted. Scoped axe WCAG A/AA and horizontal overflow checks passed at 320 and 1,440 CSS pixels.
- The HR, Payroll, and route entitlement Vitest suite passed with 90 tests in 11 files. TypeScript, scoped ESLint, and the production build passed.
