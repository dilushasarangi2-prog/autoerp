# Historical attendance and payroll employment dates

## Findings and fixes

- A retained device PIN mapping lost its employee when the employee was marked terminated. A valid pre-resignation punch was staged as unmatched, and a shared-terminal upload could stage the punch from the wrong workspace. Biometric ingestion and retry now recognize existing mappings for former employees with a recorded resignation date. The attendance engine checks the applicable civil work date, overnight shift, and period closure. New automatic mappings still require an active or on-leave employee. Affected files include `BiometricLogIngestionService.php` and `AttendancePhase3Test.php`.
- Basic pay used the employment dates, while the same draft pay run counted attendance, absence, unpaid leave, and premium or ordinary overtime throughout the entire pay period. The calculation now uses the employment dates from the proration result for all attendance and leave totals. Both the joining and resignation dates count. The pay period, historical attendance and leave records, and existing finalized payslips retain their original values. Affected files include `PayrollProrationService.php`, `PayrollCalculationEngine.php`, and `PayrollEngineTest.php`.
- The raw-punch dialog showed failed statuses without the reason supplied by the server. The dialog now displays that reason beside the status, gives the scrollable table an accessible name, and uses readable labels for direction and verification. Affected files include `BiometricDeviceManagementPage.tsx` and `docs/hr-user-guide.md`.

These changes require no migration or historical rewrite. The earlier reproduction is recorded in the biometric queue and import audit. [Earlier finding](2026-12-08-hr-biometric-queue-diagnostics-and-import.md).

## Verification

- Before remediation, the biometric regression recorded zero failures for a cross-workspace punch with a known former employee mapping. The payroll regression counted two worked days where the employment dates allowed one.
- The HR and payroll suites passed 93 tests with 1,722 assertions on SQLite under `APP_TIMEZONE=UTC` and MariaDB under `APP_TIMEZONE=Asia/Colombo`. Tests covered the overnight checkout on the last work day, the post-resignation rejection, the closed day, workspace isolation, manual retry, and a calculated pay run with historical attendance and leave outside its employment dates.
- The focused HR and payroll frontend suite passed 45 tests in nine files. TypeScript, ESLint, the production build, Pint on changed files, and `git diff --check` passed.
- Chrome at 320 CSS pixels uploaded punches on both sides of the resignation date. The log showed the former employee on both entries and explained the rejection. Keyboard scrolling and status filtering worked. Axe-core reported zero violations in the selected WCAG checks of the populated dialog.

## Verification gaps

Installed biometric hardware and representative production records remain unverified. The verified wage calculation uses a disposable test tenant and its configured pay components.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
