# Match regular payroll APIT to posted Finance payments

## Outcome

A pay run recorded APIT due through its payslips and Finance journal. The system could not show how much of that liability had actually been remitted for each employee. Regular payroll and terminal benefits can use the same withholding payable account. The IRD tax deduction certificate requires separate figures for deductions and actual remittances. [IRD APIT requirements](https://www.ird.gov.lk/en/Type%20of%20Taxes/SitePages/Advance%20Personal%20Income%20Tax%20%28APIT%29.aspx) · [IRD tax deduction certificate](https://www.ird.gov.lk/ta/Downloads/Forms_APIT_Doc/APIT_T10_2526_EST.pdf#page=1)

The **APIT remittances** action on a paid run records the part of a posted LKR Finance debit and its bank or cash credit that belongs to each selected payslip. The amount due includes employee deductions and employer-paid APIT. The user supplies the IRD receipt reference and allocation amounts. Payroll checks the original dated liability, the paying workspace, the remittance date, each payslip balance, and the available debit and funding credit. Terminal-benefit matching uses the same journal balances. Matching and removal update the pay-run version and keep an append-only history and actor. They leave the posted amounts intact. Payroll and Finance block reversals while an active match depends on the journal.

New pay-run journals identify the APIT liability line explicitly. Older payroll journals can use their original exact line description when the credit agrees with the saved run total. Apply the new table migration before enabling the application code. No data backfill is required. Combined receipts across paying workspaces, automated certificate generation, and recording service of a certificate remain separate work.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_18_100007_create_payroll_apit_remittances_table.php`, `PayrollApitRemittance.php`, `PayrollPayRun.php`, `PayrollPayslip.php` | Store and relate matches and removals with same-tenant Finance, payslip, and actor references. |
| `PayrollApitRemittanceController.php`, `PayrollApitRemittanceService.php`, `Payroll/Routes/api.php` | Add workspace-scoped, permission-checked lists and batch matching and correction endpoints. |
| `PayrollFinancePaymentMatching.php`, `PayrollTerminalBenefitPaymentService.php` | Share the Finance payment lookup, locks, and available amounts with terminal benefits. |
| `PayrollJournalPostingService.php`, `PayRunExecutionService.php`, `PayrollApitRemittanceReversalGuard.php`, `PayrollServiceProvider.php` | Identify original payable lines and guard payroll and Finance reversals. |
| `PayRunManagementPage.tsx`, `ApitRemittanceDialog.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Add the payment selection, employee allocations, balance checks, and correction history to the pay-run workflow. |
| `PayrollApitRemittanceWorkflowTest.php`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Verify and document the workflow. |

## Verification

- The full UTC SQLite suite passed with 1,815 tests and 20,834 assertions.
- The focused SQLite workflow passed with 81 assertions. It covers rollback of a partially invalid batch, access from another workspace, employee-paid and employer-paid liability, shared terminal-benefit capacity, correction history, and both reversal guards.
- The Finance, Payroll, and schema suite passed on disposable MariaDB 10.4.32 with 133 tests and 5,139 assertions.
- The HR, Payroll, and route-entitlement Vitest suite passed with 90 tests in 11 files. TypeScript, scoped ESLint, scoped PHP Pint, the production build, Markdown lint, and `git diff --check` passed.
- Chrome matched LKR 5,000 against a previously posted, untagged payroll liability of LKR 9,800. The correction preserved both records, restored the amount outstanding, and returned keyboard focus to the pay-run action. Scoped axe and layout checks passed for matching and history at 320 and 1,440 CSS pixels and for removal at 320 CSS pixels. Database readback confirmed that the LKR 9,000 Finance voucher stayed posted and the removed allocation was excluded from the active balance.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
