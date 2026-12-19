# Payroll tax effective dates and form feedback

## Resolved findings

Payroll selected tax schedules using the calendar year of the payout. A synthetic monthly payment of 140,000.00 used the higher-relief schedule on both March 31 and April 30, 2025. With an April 1 start date, payroll applies the earlier schedule to the March payout and withholds 2,400.00. The April payout uses the later schedule and withholds 0.00. The fixture uses the published first-band rates and reliefs. [Earlier APIT Table 01](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2023-2024/Table%20-%201/02.%20APIT_2324_Table_01_Text.pdf) · [2025–2026 APIT Table 01](https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%201/02.%20APIT_2526_Table_01_Text.pdf) · [Inland Revenue Act, section 20](https://www.ird.gov.lk/ta/publications/Acts_Income%20Tax_2017/IRA_Cons_Act_-_2025_Changes.pdf#page=29)

Tax tables accept an effective civil date. Payroll selects the latest applicable date across available local and shared schedules and chooses the local schedule when the dates match. An existing year-only table starts on January 1 of its recorded year. A calendar-month schedule starts on the first day of a month, and two active schedules in the same paying scope cannot share a start date.

At mobile widths, validation displayed both in the dialog and in a toast. The toast intercepted clicks on Save after the user corrected the error. Affected HR and Payroll forms now display their validation inside the form. Browser checks confirmed immediate resubmission in the tax table and department forms.

## Files

| Files | Purpose |
| --- | --- |
| `2026_12_09_100009_create_payroll_tax_table_effective_dates_table.php`, `PayrollTaxTableEffectiveDate.php`, `PayrollTaxTable.php` | Add a tenant-qualified effective-date relation while retaining the existing tax table schema. |
| `PayrollTaxTableController.php`, `PayrollTaxService.php`, `PayrollMonthlyWithholdingService.php` | Save and validate dates in the tax table transaction, then select the schedule by payout date during calculation and review. |
| `TaxTablesTab.tsx`, `payrollTypes.ts` | Display and edit the effective date. |
| `ErrorAlert.tsx`, `AttendanceManagementPage.tsx`, `BiometricDeviceManagementPage.tsx`, `EmployeeDetailPage.tsx`, `GeofencesAndKiosksTab.tsx`, `EmployeeCredentialTab.tsx`, `EmployeeRelationTab.tsx`, `EmployeeForm.tsx`, `HrMasterDataPanel.tsx`, `SalaryAssignmentsTab.tsx`, `SalaryComponentsTab.tsx`, `SalaryStructuresTab.tsx`, `StatutoryRulesTab.tsx` | Keep inline form errors visible without a duplicate toast covering the dialog actions. |
| `PayrollEngineTest.php`, `PayrollApiTest.php`, `PageStates.test.tsx` | Cover schedule boundaries and precedence, API validation and compatibility, and inline-only feedback. |
| `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` | Explain setup and record the verification and remaining findings. |

## Verification

- The full SQLite suite passed with 1,801 tests and 19,943 assertions. The focused payroll suite passed with 35 tests and 778 assertions on both SQLite and MariaDB.
- The Colombo-timezone schema, migration, history retention, and tax boundary checks passed with 11 tests and 55 assertions. A disposable SQLite copy preserved prior payroll amounts and journal links through migration, rollback, and reapply.
- Chrome corrected and saved the tax schedule immediately after validation, calculated and posted both boundary payouts, and retained the expected tax table identities. The journals each balanced at 140,000.00. Scoped checks found zero axe WCAG A/AA violations and no horizontal overflow at 320 and 1440 CSS pixels.
- Chrome corrected and saved a department after validation at 320 CSS pixels. The scoped check found zero axe WCAG A/AA violations and no horizontal overflow.
- The focused frontend suite passed with 68 tests across 11 files. TypeScript, ESLint for HR and Payroll plus the changed shared components, Vite, Pint for the changed PHP files, and `git diff --check` passed.

Employee tax classification, declarations, assessment-year cumulative withholding, and separate payment categories remain open in the HR audit. Employer configuration and production reconciliation require the applicable payroll evidence.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
