# HR attendance scan workspace dates

## Context

The scheduled attendance scan used the tenant's previous civil date for all workplaces. At 1 p.m. in Colombo and 11:30 p.m. on the previous day in Los Angeles, it created a provisional Los Angeles record for the current workday and skipped the completed workday. The scan could also flag a missing clock-out or an absence for a night shift that was still in progress.

| Files | Changes |
| --- | --- |
| `AttendanceAnomalyService.php` | An undated tenant-wide scan processes each workspace using its own previous civil date. Shared employees and records use the tenant's timezone and are scanned once. The existing manual workspace scope and explicit date filters remain available. |
| `AttendanceCalculationEngine.php` and `AttendanceAnomalyService.php` | Missing clock-out and absence checks wait for the scheduled end and clock-out grace period. The next scheduled scan revisits unresolved records for overnight shifts it encountered before they ended. |
| `AttendanceCaptureAndAnomalyTest.php` | Runs the scheduled command with Colombo and Los Angeles workspaces and a shared employee. It verifies the three civil dates, attendance statuses, and total scanned count. Overnight tests verify that a clocked-in employee and a worker with no punches are assessed after their shift. |

## Verification

- The command regression reproduced the incorrect Los Angeles date before remediation. A separate test reproduced the premature missing clock-out for an overnight shift. The attendance capture and anomaly suite then passed 12 tests with 126 assertions on SQLite.
- The final HR and payroll suite passed 117 tests with 2,017 assertions on both SQLite and MariaDB. The MariaDB profile used Asia/Colombo. Pint on changed files and `git diff --check` passed.

## Verification gaps

Existing incorrectly dated attendance records require the installation's original roster and punch evidence before reconciliation. The local scheduler check verified command registration. Production scheduling and tenant timezone data need deployment verification.

Laravel's scheduler uses configured trigger times. Its documentation notes that daylight saving transitions can affect runs scheduled in a local timezone. The HR command calculates the workdays inside the run using the workspace timezones. [Laravel task scheduling](https://laravel.com/docs/12.x/scheduling#timezones)

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
