# Match separately booked Finance payments to terminal benefits

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

Payroll can now link a previously posted Finance debit to the original employee award, an employee release, or an IRD remittance. The operator selects a journal line and confirms the supporting reference. A match records the settlement in Payroll and leaves the original Finance entries intact. Match removal retains the original association and the correction reference in history, reopens the outstanding amount, and leaves any Finance reversal to the journal owner.

The candidate journal must be a posted General or Payment journal in the paying workspace and original currency. It must have one bank or cash credit and a debit on the assessment's original liability account and dimension. A batch may include several debits, and the same debit can be allocated across assessments up to its posted amount. Payroll checks the running payable balance through subsequent business dates before accepting an older payment. Finance reversal checks for active matches while holding the same journal lock used by Payroll. This also prevents allocating a journal after Finance has reversed it.

The screen shows the available Finance debit, the journal's business date and funding account, and the resulting matched and removed entries. A same-day browser replay caught inconsistent handling of business dates stored with a timestamp. Date-only eligibility filters and a regression case now cover same-day postings on both tested engines.

Allocation across journals with several funding credits requires additional evidence and remains open, as do earlier audit items around non-cash funding and third-party terminal benefits.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_18_100004_create_payroll_terminal_benefit_payment_matches_table.php`, `PayrollTerminalBenefitPaymentMatch.php`, `PayrollTerminalBenefitPayment.php` | Retain links to the posted liability debit and funding credit, with tenant-scoped foreign keys. |
| `PayrollTerminalBenefitFinanceMatches.php`, `PayrollTerminalBenefitPaymentService.php`, `PayrollTerminalBenefitJournalService.php` | Find eligible journal debits, validate available amounts and historical balances, create links without posting, and remove matches with retained history. |
| `FinanceJournalReversalGuardInterface.php`, `JournalReversalService.php`, `PayrollTerminalBenefitMatchReversalGuard.php`, `PayrollServiceProvider.php` | Protect Finance reversals across registered sources while matched evidence is active. |
| `PayrollTerminalBenefitController.php`, `PayrollTerminalBenefitMatchRequest.php`, Payroll `Routes/api.php` | Expose versioned match and removal operations under the applicable Payroll and Finance permissions. |
| `TerminalBenefitPayments.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Add the Finance debit selector, confirmation, and match history. |
| `PayrollTerminalBenefitWorkflowTest.php`, `PayrollTerminalBenefitsPage.test.tsx` | Cover batch allocation, same-day lookup, historical balance validation, linkage without duplicate posting, removal and reversal ordering, and asynchronous preview focus. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Describe the matching and removal workflows and remaining gaps. |

## Verification

- The full UTC SQLite regression passed with 1,812 tests and 20,385 assertions. The final focused workflow and schema checks passed with 11 tests and 200 assertions.
- Finance, Payroll, and schema checks on disposable MariaDB 10.4.32 passed with 130 tests and 4,690 assertions. The final focused MariaDB rerun passed with 11 tests and 200 assertions.
- The migration upgraded a disposable SQLite copy containing a resolved assessment. Chrome matched LKR 15,000.00 of employee release and LKR 10,000.00 of original award to the same Finance debit. Removing the employee release match reopened LKR 15,000.00. A readback confirmed the original journal remained posted, the award match remained active, and the match and removal records created no new journal. Scoped axe WCAG A/AA and width checks passed at 320 and 1,440 CSS pixels.
- The HR, Payroll, and route entitlement Vitest suite passed with 89 tests in 11 files. The final TypeScript, scoped ESLint and Pint, production build, Markdown lint, and `git diff --check` passed.
