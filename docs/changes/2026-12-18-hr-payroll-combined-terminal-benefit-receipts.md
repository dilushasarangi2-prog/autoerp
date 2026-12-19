# Combine Finance receipts for a terminal-benefit shortfall

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

Payroll accepts multiple eligible Finance receipts when their total exactly matches the outstanding retention. Users can see the amount still needed, remove a selection, and review every receipt number and amount in assessment history. Payroll validates the submitted total with decimal arithmetic under the existing workspace, currency, amount, and business-date rules.

The posting retains one clearing line per receipt. Each line carries the original Finance credit, posting account, and dimension. Posting and reversal lock the receipt journals in the same order. Every linked receipt remains unavailable while the award is active or when a proposed reuse or receipt reversal predates the award reversal. Existing single-receipt requests and history continue to work through the same endpoints. The existing journal lines retain all links without a schema change.

This workflow consumes complete, dedicated receipts. Allocating a single receipt among multiple awards and recording employer-funded tax or subsequent recovery remain open.

## Files changed

| Files | Change |
| --- | --- |
| `PayrollTerminalBenefitFunding.php`, `PayrollTerminalBenefitService.php`, `PayrollTerminalBenefitJournalService.php` | Lock the selected receipts, validate their exact total, retain each funding line, and apply the reversal guards to all receipts. |
| `PayrollTerminalBenefitTransitionRequest.php`, `PayrollTerminalBenefitController.php` | Accept a distinct receipt list and expose all linked receipts in assessment history. |
| `TerminalBenefitDetail.tsx`, `TerminalBenefitAssessmentForm.tsx`, `payrollTypes.ts`, `payrollApi.ts` | Add and remove receipts, display the outstanding amount, and submit the selection only when it covers the shortfall. |
| `PayrollTerminalBenefitWorkflowTest.php` | Check combined totals, rejection of duplicate and excessive selections, per-receipt clearing, reuse protection, and reversal chronology. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document receipt selection and the open funding cases. |

## Verification

- The full UTC SQLite suite passed with 1,812 tests and 20,578 assertions. The focused workflow passed with 1 test and 338 assertions. The Finance, Payroll, and schema suite on disposable MariaDB 10.4.32 passed with 130 tests and 4,883 assertions.
- Chrome selected receipts of LKR 35,000.01 and LKR 36,999.99, rejected an excessive receipt, and verified removal and reselection. The combined LKR 72,000 award posted successfully. A database readback confirmed that reversing the award restored both exact clearing amounts while the original receipt journals stayed posted. Scoped axe WCAG A/AA and horizontal overflow checks passed at 320 and 1,440 CSS pixels.
- The HR, Payroll, and route entitlement Vitest suite passed with 90 tests across 11 files. TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
