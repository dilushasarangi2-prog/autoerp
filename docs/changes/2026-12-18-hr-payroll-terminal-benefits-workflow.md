# Employee terminal benefit assessments and Finance postings

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

Payroll can now save the Table 03 assessment against a terminated employee, using the last employment day from HR. The record retains the reviewed award reference, inputs, benefit classifications, withholding calculation, and direction deadline. Approval, cancellation, Finance posting, resolution, and reversal have versioned actions and dated history. One current assessment is allowed per employee and termination. A replacement can be prepared after cancellation or reversal.

Posting records the cash expense, employee payable and retained liability. A written IRD direction moves the retained amount into the specified employee and IRD payables. After an expired window with no direction or advice, the full amount becomes IRD payable. The workflow checks that the resolution clears the original held account, even if the chart mapping was changed after posting. Reversals keep the original journals and assessment evidence. [IRD Table 03](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%203/04.%20APIT_2526_Table_03_Text.pdf)

Posting requires LKR base currency, enough taxable cash to fund retention, an open Finance period, and the `payroll_terminal_benefit` posting profile. The Finance profile maps `salaries_expense`, `salaries_payable`, `terminal_benefit_retention`, and `withholding_payable` to distinct ledger accounts when the roles appear together. Existing tenants can configure the mappings in Finance. The seed template supplies a dedicated held-benefits account for default configuration.

Actual disbursements and remittances are handled in Finance. Linking those transactions back to the employee assessment, posting non-cash-only awards or cash shortfalls, and assessing ETF or other payer benefits remain open. Payroll uses reviewed entitlement amounts from the award source.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_18_100001_create_payroll_terminal_benefits_table.php`, `2026_12_18_100002_create_payroll_terminal_benefit_events_table.php` | Add separate tenant-linked assessments and event history with database constraints. |
| `PayrollTerminalBenefit.php`, `PayrollTerminalBenefitEvent.php`, `TerminalBenefitStatus.php`, `TerminalBenefitAction.php` | Retain reviewed evidence and define governed lifecycle transitions. |
| `PayrollTerminalBenefitService.php`, `PayrollTerminalBenefitJournalService.php` | Enforce employment identity, versioning, civil dates, retention resolution, Finance mapping and atomic event and journal recording. |
| `PayrollTerminalBenefitController.php`, `PayrollTerminalBenefitAssessmentRequest.php`, `PayrollTerminalBenefitCreateRequest.php`, `PayrollTerminalBenefitTransitionRequest.php`, Payroll `Routes/api.php` | Validate draft and transition inputs, expose scoped employee lookup, and apply role-specific access. |
| `FinanceAccountRoleCode.php`, `FinancePostingProfileCode.php`, `FinanceSeeder.php` | Define the terminal benefit posting profile and default retained liability role. |
| `PayrollTerminalBenefitsPage.tsx`, `TerminalBenefitAssessmentForm.tsx`, `TerminalBenefitDetail.tsx`, `payrollApi.ts`, `payrollTypes.ts`, `endpoints.ts` | Provide the assessment list, employee selector, review, journal history and resolution controls. |
| `hrRouteEntitlements.ts`, `payrollNavigation.ts` | Open the workflow to the applicable payroll roles. |
| `PayrollTerminalBenefitWorkflowTest.php`, `PayrollTerminalBenefitsPage.test.tsx` | Verify the API and ledgers, rollback on invalid Finance mappings, stale-approval recovery, and the calculation preview. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document the employee workflow, Finance configuration, and open audit items. |

## Verification

- Full UTC SQLite regression passed with 1,812 tests and 20,287 assertions. The focused SQLite workflow and architecture rerun with the added Finance ownership and account-drift assertions passed with 11 tests and 115 assertions.
- Payroll and database architecture gates passed on disposable MariaDB 10.4.32 with 56 tests and 1,122 assertions.
- The new migrations upgraded a copy of the earlier SQLite browser fixture. Chrome selected a terminated employee, saved a draft, approved it, posted LKR 78,000.00 held, and resolved it to LKR 28,000.00 employee payable and LKR 50,000.00 IRD payable. The assessment and resolution forms and the saved history passed scoped axe WCAG A/AA and width checks at 320 CSS pixels. The resolved history also passed at 1,440 CSS pixels.
- The HR, Payroll, and route-entitlement Vitest suite passed with 89 tests in 11 files. TypeScript, scoped ESLint and Pint, the production build, scoped Markdown lint, and `git diff --check` passed.
