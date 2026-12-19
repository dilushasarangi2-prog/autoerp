# Terminal benefit payment reconciliation

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

Payroll now records completed cash or bank payments against the original employee payout, an employee release under an IRD direction, or an IRD remittance. The screen shows the amount paid, the outstanding amount, and the Finance journal for each payment. Partial payments and corrective reversals keep their dates, funding account, reference, actor and source benefit event.

The Finance journal debits the actual liability line from the historical benefit or resolution journal and credits the selected bank or cash account. The debit keeps a link to that original journal line, including for records posted before the current role tags were added. A changed posting profile cannot move the settlement to a different liability account. The Payroll record and the Finance entry commit together. Workspace permissions, Finance posting permission, the open accounting period, and the assessment version govern the operation. Overpayments, duplicate active references on the same payable and account, and dates that would disturb the payable's recorded chronology are rejected. A payable reversal is blocked while its recorded payments remain active.

These actions record payments that already occurred and still require accounting entries. Matching disbursements previously booked through another Finance workflow remains open. The broader audit also retains the separate gaps for non-cash-only awards, cash shortfalls, and assessments from ETF or other payers. [IRD Table 03 instructions](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%203/04.%20APIT_2526_Table_03_Text.pdf)

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_18_100003_create_payroll_terminal_benefit_payments_table.php`, `PayrollTerminalBenefitPayment.php`, `TerminalBenefitPayable.php` | Preserve payment and reversal records, funding and journal links, and the payable kind. |
| `PayrollTerminalBenefit.php`, `PayrollTerminalBenefitEvent.php` | Relate the accounting events to their payments. |
| `PayrollTerminalBenefitPaymentService.php`, `PayrollTerminalBenefitJournalService.php`, `PayrollTerminalBenefitService.php` | Validate remaining balances and effective dates, settle the original Finance liability, and enforce reversal ordering. |
| `PayrollTerminalBenefitPaymentRequest.php`, `PayrollTerminalBenefitController.php`, Payroll `Routes/api.php` | Validate payment evidence, expose scoped funding accounts and payment history, and require Payroll and Finance access. |
| `TerminalBenefitPayments.tsx`, `TerminalBenefitDetail.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Display balances and journal history and provide payment recording and reversal forms. |
| `PayrollTerminalBenefitWorkflowTest.php` | Cover expired-window settlement, partial and full payments, old-source account traceability, invalid input, stale versions, duplicate references, and reversals. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document payment recording and remaining reconciliation gaps. |

## Verification

- Full UTC SQLite regression passed with 1,812 tests and 20,342 assertions. The terminal benefit workflow test passed with 108 assertions.
- Payroll and database architecture gates passed on disposable MariaDB 10.4.32 with 56 tests and 1,162 assertions.
- The migration upgraded a disposable SQLite copy containing an existing resolved assessment. Chrome recorded a LKR 10,000.00 employee release and LKR 50,000.00 IRD remittance against it. Reversing the employee payment reopened LKR 28,000.00 of employee payable and left the IRD payable settled. The saved journals were checked against the original payable and funding account lines.
- Chrome found no scoped axe WCAG A/AA violations or horizontal overflow for the payment forms and history at 320 CSS pixels and for the history at 1,440 CSS pixels.
- The HR, Payroll, and route entitlement Vitest suite passed with 89 tests in 11 files. Full TypeScript, scoped ESLint and Pint, the production build, scoped Markdown lint, and `git diff --check` passed.
