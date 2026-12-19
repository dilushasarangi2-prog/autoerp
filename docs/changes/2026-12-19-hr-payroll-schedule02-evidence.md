# Review employer and payment evidence for Schedule 02

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The employer's APIT annual statement covers all branches. The 2025/2026 Schedule 02 instructions refer to benefits paid during the year, employment ending during the year, and a 90-day cutoff for unresolved tax liability. The published worksheet records retention, deduction and one payment date. Its input prompt identifies that date as the remittance date. It calls for the actual commencement and last day of employment, a unique pay-sheet serial, and one of NIC or passport. Its identifier guidance also calls for unique employee identifiers. Repeating the same employee on several rows or choosing the last remittance date would need verified filing instructions. [IRD annual statement guide](https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3) · [IRD Schedule 02 workbook](https://www.ird.gov.lk/en/Downloads/Schedules_APIT_2021/APIT_SCHEDULE_02_wef_YA2526_v1.xlsm) · [IRD electronic filing guide, page 17](https://www.ird.gov.lk/en/eServices/Lists/FilingReturns/Attachments/14/Quick_Guide_APIT_2021_V8.pdf#page=17)

Payroll staff can record a verified legal employer for a posted award using the original evidence. Each review retains the name, tax identification number, address, reference, and reviewer. Corrections append a revision. Employer letters use that historical award evidence. A changed employer requires a corrected signed letter before further sharing, and previous signed documents and their recorded shares remain available as historical evidence.

The annual review includes employment end, retention or benefit, and actual award payment dates as ways to find cases for the selected year. It shows distinct cash award and tax remittance dates, with corrected transfers excluded from those lists. It flags cross-year dates, split remittances, and cases needing review under the 90-day rule. Focusing on a verified employer matches the current reviewed TIN and warns when known awards are outside the user's access or other awards lack reviewed payer evidence. Monthly activity continues to use business dates. Filing-ready output still needs verified identity, pay-sheet and service details, coverage of any branches or awards held outside AutoERP, and a documented IRD treatment where the annual instructions cannot resolve date placement.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_19_040001_create_payroll_terminal_benefit_employer_revisions_table.php`, `PayrollTerminalBenefitEmployerRevision.php`, `PayrollTerminalBenefit.php` | Add immutable, tenant-scoped legal employer revisions for posted awards. |
| `PayrollTerminalBenefitEmployerController.php`, `PayrollTerminalBenefitAnnualReviewController.php`, `PayrollTerminalBenefitAnnualReview.php`, Payroll `Routes/api.php` | Apply the posting permission for employer reviews and provide the annual date and employer evidence. |
| `PayrollTerminalBenefitLetter.php`, `PayrollTerminalBenefitLetterEvidence.php`, `PayrollTerminalBenefitLetters.php`, `PayrollTerminalBenefitLetterController.php` | Prepare letters from verified payer evidence and surface changes before sharing. |
| `TerminalBenefitEmployerEvidence.tsx`, `TerminalBenefitDetail.tsx`, `TerminalBenefitAnnualReview.tsx`, `TerminalBenefitLetters.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Add employer review and history, date guidance, and an employer-focused annual view. |
| `PayrollTerminalBenefitWorkflowTest.php`, `PayrollTerminalBenefitsPage.test.tsx`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Exercise and document the payer evidence and financial dates. |

## Verification

- The HR, Payroll, Finance, and architecture suite passed on SQLite and disposable MariaDB with 173 tests and 6,167 assertions on each. It covered employer revisions, masked TINs, restricted workspace coverage, correcting signed letters, and a March award paid in April that ceased to appear in the later review when the transfer was reversed.
- The HR and Payroll frontend suite passed with 101 tests across 15 files. TypeScript, scoped Payroll ESLint, the production build, scoped PHP Pint, scoped Markdown lint, and `git diff --check` passed.
- The new migration ran against a disposable copy with existing assessments and letters. Chrome verified keyboard access, masked employer evidence, and navigation between all assessments and the employer-specific review. Scoped axe and layout checks passed for the employer form and focused review at 320 and 1,440 CSS pixels.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
