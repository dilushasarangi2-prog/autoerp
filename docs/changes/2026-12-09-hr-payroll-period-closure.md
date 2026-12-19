# HR payroll period closure and cancellation

Payroll had a saved period closure flag with no close or reopen workflow. Arrears and supplementary pay checked it, while regular payroll and corrections could proceed. An unfinished standard run also had no cancellation path.

`PayrollPeriodLifecycleService.php`, `PayrollPeriodController.php`, and `PayrollPayPeriod.php` allow authorized payroll managers to close or reopen a period with a required reason and version check. Closing checks for unfinished runs and pending adjustments targeted to the period. A shared calendar supports separate closure in each workspace. An unfinished tenant-wide run blocks closing an affected workspace. New tenant-wide operations that would include a closed workspace must wait for it to reopen. A workspace cannot reopen a tenant-wide closure. The period, current workspace state, actor, timestamp, and reason are saved together.

`PayRunExecutionService.php`, `PayrollRetroactivePayService.php`, and `PayrollAdjustmentController.php` check the applicable closure inside the transaction for run creation, calculation, approval, payment, reversal, replacement, and new targeted adjustments. Reopening permits the payroll correction to proceed. Finance continues to validate the accounting period for journal posting and reversal.

`PayRunManagementPage.tsx`, `PayPeriodLifecycleModal.tsx`, and `PayPeriodSelect.tsx` display current status, history, and recovery actions. Starting a standard run lists open periods. Cancelling an unapproved run releases its draft payslips and adjustment allocations, and retains the run with the actor, date, reason, and original replacement link. The existing off-cycle draft discard endpoint keeps its prior API behavior.

Deploy the three additive migrations with this application change. They create workspace closure state, period event history, and run cancellation evidence. Reverting the migrations drops those records. A run that was cancelled keeps its terminal status on the run itself, and older application versions cannot read that status. Preserve the audit data and use a forward fix or a coordinated database and application restore if recovery is required after live use.

## Verification

- The SQLite HR, payroll, and architecture profile passed 148 tests with 2,423 assertions. The MariaDB HR and payroll profile passed 138 tests with 2,376 assertions. These include close readiness, version conflicts, cancellation, reopening for a reversal, separate closure on a shared calendar, and the closed-period filter.
- The HR and payroll frontend profile passed 57 tests in nine files. TypeScript, focused ESLint, focused Pint, the production frontend build, and `git diff --check` passed.
- Chrome verified a rejected close, a reasoned cancellation, a successful workspace close, history, exclusion from the standard run picker, reopening, and creation of a new workspace run. Four checked states at 320 or 1440 CSS pixels had zero axe violations and no horizontal overflow.
- The upgrade was applied to a copy of an earlier SQLite fixture. The original period, run, and payslip rows retained their recorded values. The persisted browser records retained the expected history and cancellation. Rollback and reapply on a separate copy preserved the existing period, run, adjustment, and payslip rows and recreated the three new tables.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
