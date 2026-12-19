# Employee withholding assignments

## Resolved finding

Regular payroll used the same schedule for everyone in a paying workspace. Payroll managers can now assign a reviewed schedule to an employee for an effective date range and record the assessment reference. Employee-only tables stay out of the default schedule selection. The schedule is selected on the payout date. A transfer with an active assignment requires a reviewed assignment in the new paying workspace.

Payroll retains the table, taxable pay, basis, and assessment reference on the payslip's calculation record. Approval and posting check the current selection against that record. The payslip shows the schedule code. The assessment reference is available through the payroll manager's assignment list.

Three synthetic employees with 80,000.00 in regular taxable pay previously received the default calculation of 0.00 each. The new workflow verified 0.00, 4,800.00, and 19,200.00 with individually reviewed schedules. The reviewed 6% and 24% rates reflect the published Table 04 first-band case and a Table 07 secondary-employment case with 250,000.00 in declared primary monthly pay. [Table 04](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%204/05.%20APIT_2526_Table_04_Text.pdf) · [Table 07](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%207/08.%20APIT_2526_Table_07_Text.pdf)

## Files

| Files | Purpose |
| --- | --- |
| `2026_12_09_100010_create_payroll_employee_only_tax_tables_table.php`, `2026_12_09_100011_create_payroll_employee_withholding_assignments_table.php`, `2026_12_09_100012_create_payroll_payslip_withholding_sources_table.php` | Add tenant-qualified schedule usage, assignment, and retained payslip evidence tables. |
| `PayrollEmployeeOnlyTaxTable.php`, `PayrollEmployeeWithholdingAssignment.php`, `PayrollPayslipWithholdingSource.php`, `PayrollTaxTable.php`, `PayrollPayslip.php` | Scope the records, define relationships, and protect recorded sources. |
| `PayrollWithholdingAssignmentController.php`, `PayrollTaxTableController.php`, `PayrollPayslipController.php`, `Payroll/Routes/api.php` | Manage assignments with workspace and version checks, validate overlapping dates, and expose only the schedule code on the payslip. |
| `PayrollMonthlyWithholdingService.php`, `PayrollTaxService.php`, `PayrollCalculationEngine.php`, `PayRunExecutionService.php`, `CalculatedWithholding.php` | Select the reviewed schedule, check for stale results, and record evidence during payroll calculation. |
| `WithholdingAssignmentsTab.tsx`, `TaxTablesTab.tsx`, `SalaryStructurePage.tsx`, `PayrollSetupList.tsx`, `PayRunManagementPage.tsx`, `PayslipStatement.tsx`, `payrollTypes.ts`, `payrollApi.ts`, `endpoints.ts` | Add employee withholding setup, show actionable validation, and display the posted schedule. |
| `PayrollEngineTest.php`, `PayrollApiTest.php` | Cover table eligibility, assignment boundaries, stale approvals, transfer review, posting, and evidence privacy. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Document the workflow and remaining withholding findings. |

## Verification

- The full SQLite suite passed with 1,802 tests and 19,993 assertions. The MariaDB payroll suite passed with 36 tests and 815 assertions.
- A disposable SQLite copy passed migration, rollback, and reapply while retaining previous payroll amounts and journal links.
- Chrome set up and assigned two employee-only schedules, showed inline feedback for overlapping dates, and posted a balanced journal totaling 240,000.00 on each side. The individual withholding amounts were 0.00, 4,800.00, and 19,200.00.
- Chrome checked the overlap feedback, assignment list, and posted statement at applicable 320 and 1440 CSS pixel widths. The scoped checks reported zero axe WCAG A/AA violations and no horizontal overflow. The statement displayed the frozen table code and omitted the assessment reference.
- The focused frontend suite passed with 68 tests across 11 files. TypeScript, ESLint for Payroll and the API endpoints, Vite, Pint for the changed PHP code, and `git diff --check` passed.

Automatic interpretation of declarations, assessment-year aggregation, and separate statutory payment treatments remain open. The audit also records a separate difference between the engine's marginal brackets and published whole-income formulas that subtract fixed amounts.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
