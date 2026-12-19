# HR roster employment dates

The roster accepted dated shifts outside employment and resolved those shifts for attendance. A legacy overnight assignment on the day before hire caused the attendance engine to reject a valid first-day clock-in.

`HrEmployee.php` defines the inclusive employment interval used by the roster, attendance, leave, and employee availability. `ShiftRosterService.php` applies it to dated assignments, rotations, recurring schedules, and both employees in a reallocation. Rotation timing can still start from an earlier pattern anchor when the effective schedule overlaps employment. The roster ignores historical assignment rows outside employment and leaves those rows available for audit. `HrShiftController.php` uses the interval for roster visibility and swap validation.

`RosterGridTab.tsx` labels dates outside employment and wraps long employee names to leave room for dates on a narrow screen. The roster shortcut for manager-created swap requests uses the manager permission. Employees with self-service access can request swaps from the Shift Swaps tab.

## Verification

- The SQLite HR, payroll, and migration suite passed 130 tests with 2,215 assertions. The MariaDB HR and payroll suite passed 128 tests with 2,190 assertions. Regressions cover the inclusive first and last days, wholly outside employees, dated and recurring assignments, two-employee reallocation, rotation anchors, and the first-day clock-in.
- Chrome verified the roster at 320 and 1440 CSS pixels. It confirmed the mobile labels and keyboard focus, long-name wrapping, a rejected pre-hire assignment followed by a successful correction in the same form, and the manager-only roster shortcut. The three audited states had zero axe violations and no page or dialog overflow.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
