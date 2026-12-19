# Finalize non-cash terminal benefits with zero retention

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Outcome

IRD Table 03 includes the market value of retirement non-cash benefits in the standard withholding test. The existing calculation correctly returned zero retention at or below the applicable threshold, but the posting step blocked even those awards when there was no cash. [IRD Table 03](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%203/04.%20APIT_2526_Table_03_Text.pdf)

An authorized Payroll user can finalize a wholly non-cash award with zero retention after confirming delivery. The finalization captures the business date and delivery reference alongside the valuation, approved assessment and actor. This records the Payroll event without creating a cash payable or Finance journal. Asset and expense accounting follows the workflow responsible for the underlying benefit. Reversing finalization requires a dated reason and preserves the delivery evidence. The existing approval, version checks, posting endpoint, and event schema support this workflow.

The detail and list views show the benefit date and finalized status, and the assessment summary shows the amounts applicable to the award. When taxable cash falls short of required retention, the form continues to display the amount requiring funding and the backend retains its posting guard. Section 86 covers payment of tax a withholding agent failed to withhold and recovery after that payment. A shortfall workflow still needs to capture the actual funding or remittance evidence before it records a recovery. [Consolidated Inland Revenue Act, section 86](https://www.ird.gov.lk/ta/publications/Acts_Income%20Tax_2017/IRA_Cons_Act_-_2025_Changes.pdf#page=90)

## Files changed

| Files | Change |
| --- | --- |
| `PayrollTerminalBenefitService.php`, `PayrollTerminalBenefitJournalService.php` | Finalize and reverse a wholly non-cash award with zero retention without posting a Finance journal. Require the reversal date to be on or after the recorded event date. |
| `PayrollTerminalBenefitsPage.tsx`, `TerminalBenefitAssessmentForm.tsx`, `TerminalBenefitDetail.tsx` | Show the applicable date, required delivery reference, finalization state, reversal action, and shortfall feedback. |
| `PayrollTerminalBenefitWorkflowTest.php`, `PayrollTerminalBenefitsPage.test.tsx` | Verify zero-retention finalization and reversal, invalid dates, stale versions, and the posting guard just above the statutory threshold. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document the workflow, Finance ownership, and open funding cases. |

## Verification

- The full UTC SQLite suite passed with 1,812 tests and 20,470 assertions. The focused workflow and calculation tests passed with 5 tests and 244 assertions. Scoped PHP Pint passed.
- The Finance, Payroll and schema suite on disposable MariaDB 10.4.32 passed with 130 tests and 4,775 assertions.
- Chrome approved, finalized, and reversed a LKR 200,000 non-cash award at the zero-retention threshold. Database readback confirmed the retained delivery and reversal evidence and verified that neither operation created a cash payment or journal. A one-cent increase in taxable remuneration produced a LKR 72,000 shortfall, and the comparison assessment stayed approved with no posting action. Scoped axe WCAG A/AA and overflow checks passed at 320 and 1,440 CSS pixels.
- The HR, Payroll, and route entitlement Vitest suite passed with 90 tests across 11 files. TypeScript, scoped ESLint, production build, Markdown lint, and `git diff --check` passed.
