# Record terminal benefit direction issue dates

## Outcome

The Schedule 02 workbook asks for the date on which the IRD issued the direction. Payroll already recorded when the employer received it, which determines whether it arrived within the retention window. The direction form now captures both dates, and the backend rejects an issue date after the recorded receipt date. The assessment history and annual review flag missing issue dates on older directions. [IRD Schedule 02 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm)

Payroll posting users can add a missing issue date under the original event in the assessment history. The operation requires the current assessment version and the paying workspace. It appends evidence with the recording user's identity and a server timestamp. The original direction, Finance journal and payment balances are preserved. Earlier API clients may omit the additional field and the record will show missing evidence. The migration makes no assumption about unknown dates.

The workbook identifies its payment-date field as the IRD remittance date and asks for either a valid NIC or passport number. The older filing guide describes the deducted amount as the remitted portion of retained tax. Filing review still needs verified employee identifiers, legal employer branch coverage, and confirmation of how to report remittances made in instalments. [IRD Schedule 02 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm) · [IRD filing guide](https://www.ird.gov.lk/en/eServices/Lists/FilingReturns/Attachments/14/Quick_Guide_APIT_2021_V8.pdf#page=17)

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_18_100005_create_payroll_terminal_benefit_direction_evidence_table.php`, `PayrollTerminalBenefitDirectionEvidence.php`, `PayrollTerminalBenefitEvent.php` | Add immutable evidence with one date per direction and same-tenant references. |
| `PayrollTerminalBenefitTransitionRequest.php`, `PayrollTerminalBenefitController.php`, `PayrollTerminalBenefitService.php`, Payroll `Routes/api.php` | Validate new dates and support authorized, versioned completion of older evidence. |
| `PayrollTerminalBenefitAnnualReview.php`, `TerminalBenefitAnnualReview.tsx`, `TerminalBenefitDetail.tsx`, `payrollTypes.ts`, `payrollApi.ts` | Show the separate dates, missing evidence, and the form to complete an older entry. |
| `PayrollTerminalBenefitWorkflowTest.php` | Verify date boundaries, rollback, workspace access, stale and repeated submissions, and unchanged financial results. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Explain the workflow and the remaining filing evidence. |

## Verification

- The full UTC SQLite suite passed with 1,812 tests and 20,701 assertions. Focused workflow and architecture checks passed with 11 tests and 504 assertions.
- The Finance, Payroll and schema suite passed on disposable MariaDB 10.4.32 with 130 tests and 5,006 assertions.
- The HR, Payroll and route entitlement Vitest suite passed with 90 tests in 11 files. TypeScript, scoped ESLint, scoped PHP Pint and the production build passed.
- The new migration applied to a disposable SQLite copy containing posted directions. Chrome verified a missing date, keyboard focus on opening and returning from the form, invalid date feedback, completion of an older direction, and posting of a new direction. Scoped axe WCAG A/AA and layout checks passed at 320 and 1,440 CSS pixels. Database readback confirmed both dates, actor IDs, linked journals, and foreign keys.
- Markdown lint and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
