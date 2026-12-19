# HR retroactive payroll employment coverage

Retroactive payroll calculated salary increases across the full pay period, including dates outside the employee's historical paid employment. It also deducted all earlier arrears linked to a payslip, even when an earlier adjustment covered different dates. A test with 10 of 22 working days paid reproduced 215.60 of arrears where 70.00 was due for the later effective date.

`PayrollRetroactivePayService.php` now uses the recorded employment interval and eligible-day fraction of the paid payslip. It distributes the prorated salary difference across the civil dates in that interval. Earlier pending and applied adjustments reduce the difference only on the dates they cover. Cancelled adjustments release their allocation, repeat requests keep their original total, and effective dates after paid employment produce no adjustment. Historical master profile changes do not change the dates used.

The additive `payroll_retroactive_pay_day_allocations` migration records immutable date amounts against each existing aggregate source. `PayrollRetroactivePaySource.php` retains the original payslip dependency for approval, posting, and reversal. The aggregate source, daily amounts, and pending adjustment are created in one transaction. The paid payslips are locked during calculation.

Earlier fully paid periods can use their recorded pay period. Earlier aggregate arrears in a fully paid period can be spread across a common recorded date range. Missing employment dates on a partially paid legacy payslip, earlier aggregate arrears for partial employment, and earlier aggregate arrears with different start dates require a source-record review. Historical arrears without a link to the original payslip also require review against the installation's records. No historical amounts are migrated into day allocations.

`PayrollAdjustmentController.php`, the payroll routes, and `EmployeeQueryService.php` provide an adjustment-manager lookup for current and former employees with paid basic salary evidence in the current workspace. The calculation uses the same workspace scope for paid evidence. `PayRunManagementPage.tsx`, `payrollApi.ts`, and `PayrollEmployeeSelect.tsx` use that lookup, show the amount queued, and explain a historical evidence rejection with the relevant payslip. The effective date is limited to the start of the selected target period.

## Verification

- The final SQLite HR, payroll, and architecture profile passed 144 tests with 2,351 assertions. The MariaDB HR and payroll profile passed 134 tests with 2,304 assertions. The HR and payroll frontend profile passed 55 tests. TypeScript, focused ESLint, Pint, the production frontend build, and `git diff --check` passed.
- `PayrollEngineTest.php` covers partial employment, a later higher raise and earlier lower raise, exact retries, release after cancellation, payment and reversal dependencies, retained source amounts, and legacy evidence errors.
- Chrome selected a former employee, showed the legacy payslip review error, cancelled the pending legacy adjustment, queued 90.9090 for the historical 10-of-22-day payslip, and returned no adjustment on an exact retry. Four rendered states at 320 or 1440 CSS pixels had zero axe violations and no page or dialog overflow.
- Applying, rolling back, and reapplying the day allocation migration on a copied SQLite installation preserved the paid payslips, adjustments, and aggregate sources. Rollback removes the new daily breakdowns.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
