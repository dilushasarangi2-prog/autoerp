# HR scheduled maintenance recovery

## Context

The compensatory off job stopped at the first inconsistent balance. Affected employees shared a transaction with all their own claim expirations, but the failure also prevented the job from reaching other employees and tenants. Carry-forward expiry could deduct more than an employee's available credit, resulting in a negative balance.

| Files | Changes |
| --- | --- |
| `RunForHrTenants.php` and the three HR maintenance commands | Run each eligible tenant in its trusted context. Report unexpected exceptions with the tenant and command, continue the remaining tenants, and return a failing exit status when any unit fails. |
| `CompOffEntitlementService.php` and `LeaveBalanceReconciliationException.php` | Roll back all expiration writes for an employee whose balance is missing or insufficient. Continue valid employees and report the reconciliation issue to the command. |
| `LeaveCarryForwardService.php` and `LeaveManagementService.php` | Check the available balance before expiring carried credit. Roll back a failed balance update and proceed with the other balances. Recheck employment status, dates, and workspace under the employee lock before posting entitlements. |
| `ExpireCompOffCommand.php` and `RefreshLeaveEntitlementsCommand.php` | Log the tenant and employee associated with a reconciliation issue so it can be investigated after a scheduled run. |
| `LeaveManagementPhase2Test.php` and `AttendanceCaptureAndAnomalyTest.php` | Exercise rollback after a partial expiry, a successful retry, isolation within and between tenants, rejection of a negative balance, and reporting of an unexpected scan failure. |

## Verification

- Before remediation, the comp-off command threw an exception and the carry-forward command changed a 0.50-day balance to −0.50 days. The focused leave and attendance tests then passed 30 tests with 429 assertions.
- The HR and payroll suite passed 120 tests with 2,046 assertions on SQLite and MariaDB. The first MariaDB attempt exhausted the Windows paging file. The serial rerun passed. Pint and `git diff --check` passed.
- The full SQLite backend suite passed 1,768 tests with 19,290 assertions.
- Laravel supports reporting an exception while work continues and retrying a transaction after a deadlock. The HR command uses the framework exception handler, and the balance services retain their existing transaction retries. [Laravel exception reporting](https://laravel.com/docs/12.x/errors#the-report-helper) · [Laravel database transactions](https://laravel.com/docs/12.x/database#database-transactions)

## Verification gaps

The inputs are synthetic. Any existing balance reported by the scheduled job needs reconciliation against the installation's original leave records. The logs identify affected records and the job leaves their values available for review.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
