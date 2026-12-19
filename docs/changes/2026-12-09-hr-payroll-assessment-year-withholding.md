# Assessment-year withholding in Payroll

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)

## Context and outcome

The previously available monthly schedule produced 3,000.00 on the 200,000.00 March payment in the Sri Lankan Inland Revenue Table 05 example. The reviewed assessment-year schedule now reproduces the published 6,000.00 in February and 12,000.00 in March. The March calculation assesses 18,000.00 against 2,100,000.00 in cumulative taxable pay and credits 6,000.00 already withheld. [APIT Table 05 worked example](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%205/06.%20APIT_2526_Table_05_Text.pdf)

Payroll managers can assign an approved April-to-March schedule and record outside earnings and withholding using a verified source such as a prior employer’s T-10. The setup checks the dates for overlap with paid AutoERP records. Calculation includes eligible paid regular, correction, bonus, and supplementary payslips in the applicable payer scope. It uses pre-contribution taxable earnings and recorded withholding. A paid assessment retains the formula, opening values, totals, and each source payslip. Approval and posting recheck the sources, and an earlier source payment can only be reversed after its dependent paid assessments have been reversed.

The workflow uses an employee assignment reviewed by Payroll to determine when assessment-year withholding applies. It deducts zero if earlier withholding already covers the assessment. Automatic selection based on statutory declarations and any separate year-end adjustment remain outstanding. [IRD APIT forms](https://www.ird.gov.lk/en/Downloads/SitePages/Forms.aspx)

## Changed files

| Files | Purpose |
| --- | --- |
| `2026_12_09_100015_create_payroll_withholding_openings_table.php`, `2026_12_09_100016_create_payroll_payslip_assessment_year_withholdings_table.php`, `2026_12_09_100017_create_payroll_payslip_assessment_year_sources_table.php` | Add tenant-qualified opening and retained calculation records through forward migrations. |
| `PayrollWithholdingOpening.php`, `PayrollPayslipAssessmentYearWithholding.php`, `PayrollPayslipAssessmentYearSource.php`, `PayrollEmployeeWithholdingAssignment.php`, `PayrollPayslip.php`, `PayrollTaxTable.php` | Scope the evidence, protect the paid records, and define the associated relationships. |
| `PayrollWithholdingBasis.php`, `CalculatedWithholding.php`, `PayrollAssessmentYearWithholdingService.php`, `PayrollWithholdingService.php` | Add the assessment-year calculation and use it from the existing withholding entry point. The renamed withholding service also handles individual runs and calendar months. |
| `PayrollCalculationEngine.php`, `PayRunExecutionService.php` | Check and record the sources in payroll transactions, serialize off-cycle posting against the assessment, and protect dependent paid evidence during reversal. |
| `PayrollTaxTableController.php`, `PayrollWithholdingAssignmentController.php`, `PayrollPayslipController.php` | Validate the schedule and reviewed opening data. Return the period and formula needed to display an assessment-year payslip. |
| `TaxTablesTab.tsx`, `WithholdingAssignmentsTab.tsx`, `PayslipStatement.tsx`, `payrollTypes.ts` | Add the assessment-year configuration, reviewed opening fields with validation, and a statement section for the recorded year and formula. |
| `PayrollEngineTest.php`, `PayrollApiTest.php` | Exercise published amounts, prior contributions and bonus accounting, stale approvals, reversal order, backdating, schedule bounds, and versioned opening changes. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Update setup and recovery instructions and track the remaining statutory workflow. |

## Verification

- The full SQLite suite passed in UTC with 1,805 tests and 20,103 assertions. The focused payroll, tenant isolation, and migration suites passed with 49 tests and 949 assertions. MariaDB Payroll passed with 39 tests and 902 assertions.
- A two-connection MariaDB rehearsal held the March regular payment before its final state write while a February off-cycle payment waited for the tenant lock. The March payment committed. The second connection rejected its earlier posting after reading the newly paid assessment. The bonus stayed approved with no Finance journal.
- A disposable historical SQLite copy passed the three forward migrations, their rollback, and reapplication before any new assessment data was entered. Paid payroll amounts, statuses, and Finance references matched throughout.
- Chrome set up the annual schedule, returned inline feedback for an invalid opening date, and approved and posted February and March. The verified Finance journals balanced at 100,000.00 for February regular payroll, 100,000.00 for the bonus, and 200,000.00 for March. The March payslip showed the year and formula. The opening reference and cumulative remuneration stayed in the review evidence.
- Chrome checked opening date validation at 320 CSS pixels and the posted statement at 320 and 1440 CSS pixels. The scoped checks reported zero axe WCAG A/AA violations and no horizontal overflow.
- The focused frontend suite passed with 68 tests in 11 files. TypeScript, Payroll ESLint, the Vite production build, Pint for the changed PHP files, and `git diff --check` passed.
- Markdown lint passed for the three updated HR documents after formatting the guide’s list boundaries. The repository-wide Markdown run found existing issues in other documents.

## Deployment and rollback

The three migrations add tables without rewriting payroll history. After live assessments have been posted, retain their schema and evidence during a code rollback and reconcile any restoration against the Finance ledger and recorded source payments.
