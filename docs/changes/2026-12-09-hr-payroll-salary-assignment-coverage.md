# HR payroll salary assignment dates and proration

A salary assignment that covered only part of June produced a full month of basic pay. Selecting a salary structure could also hide a second applicable assignment under another structure. Approval accepted an earlier rate after the source assignment changed. Separately, rounding the working-day fraction before multiplying produced 999.90 instead of 1,000.00 for 10 of 22 days at a base salary of 2,200.

`PayRunExecutionService.php` and `PayrollEmployeeSalaryAssignment.php` evaluate assignments against the employee's payable dates in the selected period. Regular payroll uses one assignment covering those dates. It reports incomplete or multiple assignments with the employee number and date range. The guard considers other structures when testing for conflicts and ignores assignments wholly outside employment. This implements the existing workflow documented in the user guide, where regular rate changes align with pay period boundaries.

Approval and payment recheck the included employees' assignment coverage, structure, base salary, payment method, and reconstructed basic pay. The new `PayrollPayslipSalarySource.php` model records the source assignment and hourly rate. The additive migration creates a single retained source record per payslip with tenant-qualified foreign keys. Draft recalculation replaces the evidence, and reversal preserves approved evidence. Earlier payslips have no saved assignment identity or hourly rate, so those inputs require source-record review where material. Previously posted values are retained.

`PayrollCalculationEngine.php` and `PayrollProrationService.php` multiply the basic salary and fixed component amounts by eligible days before dividing by the standard days. `SalaryAssignmentsTab.tsx` explains the date rule near the form, and the pay run alert displays the recovery steps returned by payroll.

## Verification

- Regressions reproduced full pay from a partial assignment, approval with a stale salary, and the truncated 10-of-22-day amount. `PayrollEngineTest.php` covers start and end boundaries, a conflict across different structures, a valid last employment day, the exact fixed allowance, stale approval and payment, reversal retention, and valid administrative changes outside the terms used.
- The salary assignment API tests cover rejecting a shared boundary day and accepting adjacent periods.
- The SQLite HR, payroll, and architecture suite passed 142 tests with 2,317 assertions. The MariaDB HR and payroll suite passed 132 tests with 2,270 assertions. The HR and payroll frontend suite passed 55 tests. The production build, TypeScript, focused ESLint, Pint, and `git diff --check` passed.
- Chrome verified a blocked calculation, editing the assignment, exact recalculation, rejection after a salary edit, and successful recalculation and approval. Four states at 320 or 1440 CSS pixels had zero axe violations and no page or dialog overflow.
- The migration was applied to a copied SQLite installation. Upgrade, rollback, and reapply preserved the original run, payslips, and line-item values. Rollback removes the newly recorded salary source rows.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
