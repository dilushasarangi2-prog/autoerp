# Apply posted receipts to terminal-benefit retention shortfalls

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

Payroll can post an approved terminal-benefit assessment when a posted Finance receipt covers the exact retention shortfall. The picker shows the receipt number, business date, amount, and description. It uses the paying workspace's LKR journals and verifies a cash or bank debit and a credit to the configured funding liability. The receipt must be dated on or before the retention date. The operator checks the payer and assessment against the receipt evidence.

Posting clears the receipt credit and records the full held tax amount. Any remaining employee cash follows the original payable workflow. The actual receipt stays in Finance and the generated journal line links to its credit. The assessment history displays the receipt number. The existing journal metadata and source-line index support the link without a migration.

Payroll and Finance lock the receipt when applying or reversing its use. An active award prevents further use or reversal of its receipt. The system also prevents applying or reversing a receipt on a date earlier than the reversal that restored its capacity. The direction, expiry, and payment workflow applies to the resulting payables. Existing Finance setups need the dedicated funding role and posting profile mapping when they use this feature.

Combined receipts, employer-funded tax, and recovery after tax paid by the employer need their own evidence and accounting treatment. [IRD Table 03](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%203/04.%20APIT_2526_Table_03_Text.pdf) · [Inland Revenue Act, section 86](https://www.ird.gov.lk/ta/publications/Acts_Income%20Tax_2017/IRA_Cons_Act_-_2025_Changes.pdf#page=90)

## Files changed

| Files | Change |
| --- | --- |
| `PayrollTerminalBenefitFunding.php`, `PayrollTerminalBenefitService.php`, `PayrollTerminalBenefitJournalService.php` | Validate the receipt evidence, retain the source line, enforce reversal dates, and post the clearing debit atomically with the award. |
| `FinanceAccountRoleCode.php`, `FinanceSeeder.php` | Define the separate funding liability and default profile mapping. |
| `FinanceJournalReversalGuardInterface.php`, `JournalReversalService.php`, `PayrollTerminalBenefitMatchReversalGuard.php` | Pass the reversal date to the guard, and protect active and previously reversed allocations. |
| `PayrollTerminalBenefitController.php`, `PayrollTerminalBenefitTransitionRequest.php`, Payroll `Routes/api.php` | Authorize the lookup and funded action, validate the selected receipt, and expose the receipt number in the assessment event. |
| `TerminalBenefitDetail.tsx`, `TerminalBenefitAssessmentForm.tsx`, `PayrollTerminalBenefitsPage.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Show shortfall guidance, support receipt selection, and retain the booked receipt in history. |
| `PayrollTerminalBenefitWorkflowTest.php` | Verify eligibility, balanced posting, reuse protection, and reversal chronology. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document Finance setup, operations, and the remaining funding cases. |

## Verification

- The full UTC SQLite suite passed with 1,812 tests and 20,518 assertions. The final focused workflow passed on SQLite and MariaDB with 1 test and 278 assertions on each. The broader disposable MariaDB 10.4.32 Finance, Payroll, and schema suite passed with 130 tests and 4,823 assertions.
- In Chrome, Payroll linked a posted LKR 72,000 receipt to a wholly non-cash award. An IRD direction produced LKR 22,000 in employee release and LKR 50,000 in IRD payables. A database readback verified the original posted receipt, funding liability clearance, and matching held and resolution amounts. Scoped axe WCAG A/AA checks and horizontal overflow checks passed at 320 and 1,440 CSS pixels.
- The HR, Payroll, and route entitlement Vitest suite passed with 90 tests in 11 files. TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
