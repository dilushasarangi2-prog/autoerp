# Verify employee and service records for Schedule 02

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

Schedule 02 calls for the payroll name with initials, a pay-sheet serial, and the actual commencement and last day of employment. Regular APIT certificate evidence records periods within one assessment year. It cannot establish the original commencement of a long-running employment. [IRD Schedule 02 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm) · [IRD annual statement instructions](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3)

Payroll can record the name, pay-sheet serial, actual employment start, and supporting reference against a posted terminal award. The award provides the last day of employment. The saved review links the exact existing employer and HR tax-identity revisions, leaving full identifiers in the protected HR record. The editor binds those sources when review starts and rejects a save if another user changes them. The annual list shows missing, current and stale employee reviews without exposing identity details. Earlier reviews retain their original references when HR withdraws a tax identity or Payroll revises the payer. A review without an employee TIN keeps the recorded HR status and leaves filing-year treatment for the Schedule 02 preparation workflow.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_19_050001_create_payroll_terminal_benefit_schedule_reviews_table.php`, `PayrollTerminalBenefitScheduleReview.php`, `PayrollTerminalBenefit.php`, `HrEmployee.php`, `TerminalBenefitScheduleEvidenceStatus.php` | Add immutable, tenant-scoped links between the award, verified employee identity and payer evidence. |
| `PayrollTerminalBenefitScheduleController.php`, `PayrollTerminalBenefitScheduleEvidence.php`, `PayrollTerminalBenefitAnnualReview.php`, Payroll `Routes/api.php` | Scope reviews to the authorized award, validate dates and evidence versions, mask identity fields, and expose review status in the annual list. |
| `TerminalBenefitScheduleEvidence.tsx`, `TerminalBenefitDetail.tsx`, `TerminalBenefitAnnualReview.tsx`, `payrollTypes.ts`, `payrollApi.ts` | Add the review form, source status, and history in the terminal-benefit workflow. |
| `PayrollTerminalBenefitWorkflowTest.php`, `PayrollTerminalBenefitsPage.test.tsx`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Cover changed sources, historical identity, permissions, and the review workflow. |

## Verification

- The focused SQLite workflow and architecture gate passed with 11 tests and 750 assertions. The broader HR, Payroll, Finance, and architecture suite passed on SQLite and disposable MariaDB with 173 tests and 6,239 assertions on each engine. The lifecycle test covered the pay-sheet serial and service date, source changes while editing, masked NIC and passport values, and retention of the original review after an identity withdrawal.
- Chrome verified the employee evidence form at 320 and 1,440 CSS pixels, plus review history and the stale annual-review status at desktop width. It saved a pay-sheet serial beginning with zeros, confirmed that the API masked identity values, and verified that withdrawing the HR identity invalidated the review. The new migration ran on a disposable copy containing an existing assessment, employer review, and signed letter.
- TypeScript, the production build, 102 focused frontend tests, scoped ESLint, PHP Pint, Markdown lint, and `git diff --check` passed. The browser also identified an accessible-name mismatch on the employer filter. The label now matches the visible action and passed the follow-up axe check and five frontend tests for the affected screen.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
