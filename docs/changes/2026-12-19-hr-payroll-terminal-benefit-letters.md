# Record and share terminal benefit letters

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Outcome

The IRD's terminal-benefit release process calls for an employer's award letter, with verified service dates and benefit-specific details. Gratuity evidence includes the calculation basis and uniform-scheme status. The employee may also need separate T-10s and fund records. [IRD release guidance](https://www.ird.gov.lk/en/Shared%20Documents/Terminal_Benefits_2025_E.pdf#page=2) · [IRD application form](https://www.ird.gov.lk/en/Downloads/Forms_Directions/PAYE_Term_Ben_E.pdf)

Payroll can prepare the worksheet from a posted assessment. It uses the paying workspace's legal profile and the existing assessment, direction, and payment records. It distinguishes the original retention, amounts payable under the resolution, and actual cash transfers. Staff enter the evidence the assessment does not carry, including the service start and applicable award particulars. AutoERP rechecks the worksheet against the current assessment at upload and stores the employer-signed PDF and encrypted worksheet. A replacement keeps the previous letter and its sharing history. The signing date covers all events and payments included on the worksheet.

Staff with Payroll posting permission can share a signed letter with the employee's active linked account or download it for separate delivery. The employee accesses the current shared letter alongside their T-10s in **My tax certificates**. Replacing the letter, reversing its assessment, or unlinking the employee account removes the older share from the employee view. The new tables are forward migrations. They add an immutable letter register and an immutable history of sharing without rewriting assessment or certificate records.

## Files changed

| Files | Change |
| --- | --- |
| `2026_12_19_030001_create_payroll_terminal_benefit_letters_table.php`, `2026_12_19_030002_create_payroll_terminal_benefit_letter_shares_table.php`, `PayrollTerminalBenefit.php`, `PayrollTerminalBenefitLetter.php`, `PayrollTerminalBenefitLetterShare.php` | Add tenant-scoped immutable records with retained links to the assessment, replacement, and account. |
| `PayrollTerminalBenefitLetterEvidence.php`, `PayrollTerminalBenefitLetters.php`, `PayrollTaxDocumentRecipient.php`, `PayrollApitCertificatePortal.php` | Prepare and freeze the signing evidence, store the private PDF, and reuse the active linked-account check across tax documents. |
| `PayrollTerminalBenefitLetterController.php`, Payroll `Routes/api.php` | Authorize and expose staff and employee workflows. |
| `TerminalBenefitDetail.tsx`, `TerminalBenefitLetters.tsx`, `TerminalBenefitLetterDownload.tsx`, `MyTaxCertificatesPage.tsx`, `payrollApi.ts`, `payrollTypes.ts` | Provide staff preparation, upload, sharing and history, plus private employee downloads. |
| `PayrollTerminalBenefitWorkflowTest.php`, `MyTaxCertificatesPage.test.tsx`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Exercise and document the new workflow. |

## Verification

- The focused SQLite lifecycle passed with 528 assertions. It exercised exact amounts, optional award fields stored as null, stale worksheet rejection, signed file retention, wrong-account and wrong-workspace requests, replacement, and staff and employee downloads.
- The HR, Payroll, Finance, and architecture suite passed on SQLite and disposable MariaDB 10.4.32 with 173 tests and 6,110 assertions on each. The forward migrations also ran on a disposable copy containing an existing terminal-benefit assessment.
- The focused frontend suite passed with 100 tests across 15 files. TypeScript, scoped Payroll ESLint, and the production build passed.
- The Chrome rehearsal prepared, recorded, and shared a synthetic signed PDF. The employee downloaded the original bytes, and direct access by an unrelated signed-in account returned 404. Scoped axe and layout checks passed on the signing worksheet and employee view at 320 and 1,440 CSS pixels, and on the preparation form at 320 CSS pixels. Keyboard navigation opened and closed the assessment and reached the employee letter list.
- Scoped PHP Pint, scoped Markdown lint, and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
