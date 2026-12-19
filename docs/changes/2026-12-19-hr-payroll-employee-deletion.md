# Preserve employees with payroll salary assignments

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

An employee with a salary assignment and no attendance or leave history could be deleted in HR. The regular payroll calculation uses the live employee record, so an ordinary profile deletion could remove a worker from the calculated pay run. Payroll now supplies a guard through HR's existing archive contract. The guard uses tenant-scoped salary assignments and tells HR to use the employee status workflow. The assignment and the employee remain available to the regular pay run.

`PayrollServiceProvider` registers `PayrollEmployeeArchiveBlocker`. `PayrollEngineTest` covers the HR deletion attempt and then calculates the pay run to check that the employee remains included.

## Verification

- SQLite reproduced the successful deletion before the guard was added.
- The focused SQLite suites passed 27 tests and 344 assertions after the fix, including a regular pay run that still included the protected employee.
- The MariaDB follow-up passed 29 tests and 398 assertions across the salary assignment guard, leave balance visibility, employee deletion, and finalized roster history.
