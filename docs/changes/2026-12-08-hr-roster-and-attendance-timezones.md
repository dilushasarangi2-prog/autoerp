# HR roster and attendance on daylight-saving transitions

## Findings and changes

- Attendance calculated scheduled minutes in the PHP process timezone, while punches and grace periods used the workspace timezone. In the regression, the complete New York spring shift recorded 420 worked minutes against 480 scheduled minutes and would have counted as half a paid workday. The same clock labels around the fall transition also gave payroll the wrong overtime total. `AttendanceCalculationEngine.php` now measures the scheduled and worked intervals on the same workspace timeline. `ResolvedShiftData.php` determines the end date before resolving the clock time, so normalization on the starting date cannot move a correct clock-out on the following date.
- Overnight inference also used the PHP timezone. A New York spring clock change caused a 02:30 to 03:00 Colombo shift to be interpreted as overnight. `HrShift.php` and `ShiftRosterService.php` now infer the day of the end time from the configured civil clock labels and the shift's explicit overnight setting. Both the individual and batched resolvers use the same rule.
- The roster hid clock-out times in a mouse tooltip. The shift list could display “Same day” for a shift the roster treated as overnight. `HrShiftController.php` exposes the effective next-day flag for shift templates and dated roster entries, including assignment overrides. `hrTypes.ts`, `RosterGridTab.tsx`, and `ShiftsAndBreaksTab.tsx` show the effective timing in the table. The shift form identifies the explicit next-day override. The roster section of `docs/hr-user-guide.md` describes the new label.

Carbon calculates fractional elapsed minutes between timestamps, and PHP uses the default timezone when an unqualified datetime is parsed without an explicit timezone. [Carbon date differences](https://carbonphp.github.io/carbon/guide/date-time-manipulation/difference.html) · [PHP datetime construction](https://www.php.net/manual/en/datetimeimmutable.construct.php)

## Verification

- The two attendance regressions failed against the previous code. `AttendancePhase3Test.php` now covers spring and fall overnight work, a clock-out on the day after the spring change, Colombo shifts on a New York server, and payroll aggregation. `ShiftManagementPhase1ATest.php` verifies the template and assignment override through the API.
- The full SQLite backend suite passed 1,772 tests with 19,343 assertions under `APP_TIMEZONE=UTC`. The MariaDB HR and payroll suite passed 124 tests with 2,099 assertions under `APP_TIMEZONE=Asia/Colombo` on a disposable database.
- The roster suite passed 9 tests. `RosterSchedulerPage.test.tsx` verifies visible clock-out times and next-day labels. The focused TypeScript and ESLint checks, Vite production build, and Pint passed.
- Chrome verified populated roster and shift tables on a disposable SQLite fixture at 320 and 1440 CSS pixels. The four states had zero axe violations, no page overflow, and no HR API or runtime errors.

## Deployment verification

Stored attendance and payroll history requires the affected workspace dates, timezones, and original punches to verify prior calculations. Production devices and scheduler runs remain unverified.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
