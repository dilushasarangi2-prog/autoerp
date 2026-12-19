# HR payroll workspace ownership and transfers

A workspace manager starting a run from a shared pay period produced a tenant-wide run. Replacements of runs on shared periods could also lose the original paying workspace. Transferring an employee made the original workplace's salary history unavailable to the arrears form. Duplicate period dates reached the database uniqueness error.

`PayRunExecutionService.php`, `PayrollPayRun.php`, and `PayrollPayRunController.php` bind workspace-created runs to the paying workspace and retain that workspace on replacements. The workspace controls salary structure selection, attendance, leave, adjustments, loans, tax, and contribution inputs. A replacement includes eligible employees from the original payslips after a transfer and reports missing assignments instead of silently omitting them. Workspace routes expose old tenant-wide runs as read-only history. The trusted tenant-wide service path remains available for authorized administration.

`PayrollRetroactivePayService.php`, `PayrollPayslip.php`, `PayrollAdjustment.php`, and the off-cycle workflow use paid payslips from the original workspace as the authority for a transferred employee's arrears. The original workspace owns the resulting adjustment and supplementary run. A supplementary run for a transferred employee requires a paid source explicitly assigned to the paying workspace. Workspace-free legacy payslips retain the employee's existing workspace visibility. Existing wage assignments owned by the original workspace remain available to its authorized payroll managers.

`OffCyclePayRunForm.tsx` lists pending adjustments for the selected period. The employee filter is optional, and selection is limited to one employee. `PayRunManagementPage.tsx` identifies tenant-wide history without offering workspace actions on it. `PayrollPeriodController.php` returns a date validation message for duplicate calendar entries without revealing private period details from another workspace.

The existing tenant-wide uniqueness rule for a payroll cycle and date range remains in place. Configured shared periods support separate workspace runs. Independent calendars with matching dates require a decision on workspace-specific uniqueness and a forward upgrade plan for the committed baseline. This change adds no schema migration.

## Verification

- Two regressions reproduced the unscoped run and the missing transferred employee. The final engine tests cover workspace-only calculation on a shared period, original-workspace replacement after transfer, exclusion of the destination's overtime and adjustments, missing assignment validation, and historical arrears through supplementary posting.
- API and frontend tests cover duplicate calendar feedback, read-only tenant-wide history, and off-cycle selection without the active employee filter.
- The final SQLite HR, payroll, and architecture profile passed 146 tests with 2,381 assertions. The MariaDB HR and payroll profile passed 136 tests with 2,334 assertions. The HR and payroll frontend profile passed 55 tests. TypeScript, focused ESLint, Pint, the production frontend build, and `git diff --check` passed.
- Chrome verified the transferred employee's arrears and supplementary draft, duplicate period recovery, and calculation from a shared calendar. The three audited states at 320 or 1440 CSS pixels had zero axe violations and no page or dialog overflow. The persisted browser records retained the original paid source and included only the local employee in the standard run.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
