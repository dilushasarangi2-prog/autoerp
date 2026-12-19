# Keep shared leave balances visible after a workspace change

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The leave service reused a shared balance by employee, leave type, and year. The list filtered by the balance's recording workspace. An employee who moved to another workspace could therefore apply against a shared balance that the employee and destination manager could not see. The list now uses the employee's current workspace for shared leave types. Workspace-specific types remain visible in the workspace that owns their balance. The query preserves employee ownership checks and tenant scope. Original balances, carryover, and approved requests retain their recorded values.

Employee deletion now checks for leave balances alongside leave requests and compensatory-off claims. This preserves accrued entitlement even when the employee has never applied for leave.

## Files changed

| File | Change |
| --- | --- |
| `app/Modules/Hr/Models/HrLeaveBalance.php` and `app/Modules/Hr/Http/Controllers/HrLeaveController.php` | Use the employee's current workspace for shared balances and the owning workspace for local balances. |
| `app/Modules/Hr/Services/EmployeeQueryService.php` | Reject employee deletion when a leave balance is retained. |
| `tests/Feature/Hr/LeaveManagementPhase2Test.php` and `tests/Feature/Hr/EmployeeBlockerTest.php` | Exercise destination and origin manager visibility, employee self-service, and retained entitlement on attempted deletion. |

## Verification

- SQLite reproduced the missing destination balance. The leave and employee deletion test suites then passed 26 tests and 342 assertions on both SQLite and MariaDB.
