# HR roster employee deletion guard

## Context

Employee deletion already checked direct shift assignments. It still succeeded for employees referenced by rotation assignments, swap requests, and shift reallocations. The roster records survived, but ordinary roster lookups could no longer resolve the employee. This broke the existing lifecycle rule that employees referenced by HR operations should be deactivated so their records remain available.

| Files | Changes |
| --- | --- |
| `HrEmployee.php` | Defines the employee's rotation assignments, both swap roles, and both reallocation roles. |
| `EmployeeQueryService.php` | Checks all roster references under the employee deletion lock and returns the existing conflict response when the employee is in use. |
| `EmployeeBlockerTest.php` | Exercises a rotation created through the roster service, both participants in a swap, and both participants in a reallocation. Unreferenced employees can still be deleted. |

## Verification

- Both new tests failed before remediation because the deletion succeeded. The focused SQLite employee blocker suite then passed six tests with 17 assertions.
- The HR and payroll suite passed 115 tests with 1,999 assertions on SQLite and MariaDB. Pint on changed files and `git diff --check` passed.

## Verification gaps

Employees already soft-deleted while linked to old roster records need an installation-specific review before reinstatement. The deletion guard applies to future operations.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
