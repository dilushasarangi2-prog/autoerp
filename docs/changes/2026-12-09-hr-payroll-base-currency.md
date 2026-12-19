# Base currency in payroll calculations and posting

The salary structure API accepted a currency different from the tenant’s base currency. A disposable rehearsal calculated and posted a salary from that structure. Finance used its numeric amounts as base-currency amounts because the payroll workflow has a single accounting currency.

| Files | Change |
| --- | --- |
| `PayrollSalaryStructure.php` and `PayrollStructureController.php` | Validate the currency on setup and expose incompatible legacy structures for review. Keep the recorded currency of a legacy structure with salary assignments or payroll history. |
| `PayrollAssignmentController.php`, `PayrollSalaryStructureSelect.tsx`, `SalaryAssignmentsTab.tsx`, `SalaryStructuresTab.tsx`, `payrollApi.ts`, and `payrollTypes.ts` | Offer compatible active structures for new assignments. Flag the recorded currency on legacy setup and require the reviewed salary and hourly rate when replacing a legacy assignment's structure. |
| `PayRunExecutionService.php` | Bar incompatible salary structures from regular calculation, approval, and posting. Protect standard and off-cycle workflows from queued arrears based on incompatible historical salary. |
| `PayrollRetroactivePayService.php` | Validate the current assignment and the historical payslip’s structure before comparing salary amounts for automatic arrears. |
| `PayrollApiTest.php`, `PayrollEngineTest.php`, `PayRunManagementPage.tsx`, `PayRunManagementPage.test.tsx`, `docs/hr-user-guide.md`, and `docs/notes/2026-12-07-hr-end-to-end-audit.md` | Cover setup and recovery, display the underlying currency issue, and document the evidence kept for historical review. |

New structures can inherit the tenant’s base currency or specify it explicitly. An approved run affected by incompatible salary evidence can be reversed and replaced after the salary is reviewed and reassigned. Existing paid records and their journals keep the recorded values. The change requires no schema migration.

## Verification

- The full SQLite suite passed 1,799 tests with 19,861 assertions under UTC. The Colombo SQLite HR, payroll, Finance, and architecture profile passed 237 tests with 6,142 assertions. The fresh MariaDB 10.4.32 Payroll profile passed 33 tests with 712 assertions. All 66 focused frontend tests passed. Project-wide TypeScript, focused ESLint and Pint, the production frontend build, and `git diff --check` passed.
- Chrome verified that posting rejected a legacy approval, the structure showed its recorded currency, and new assignments excluded the structure. Reassignment cleared the old salary inputs and accepted the reviewed base-currency salary. The replacement posted a balanced journal of 577.50 in the base currency. The reversed payslip and its original structure retained their recorded amounts and currency reference. Four states at 320 or 1440 CSS pixels had zero axe violations and no horizontal overflow.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
