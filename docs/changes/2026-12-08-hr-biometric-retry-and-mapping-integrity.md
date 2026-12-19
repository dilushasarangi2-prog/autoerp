# HR biometric retries and mapping integrity

## Findings and fixes

| Finding | Change | Affected files |
| --- | --- | --- |
| Retrying a failed punch after a device PIN was reassigned could credit the new employee. | A failed raw punch keeps its original employee. A retry resolves a PIN only for a raw punch that has no employee. It skips punches that already link to an attendance record. | `BiometricLogIngestionService.php`, `BiometricDeviceService.php`, `AttendancePhase3Test.php` |
| Operators could retry a shared terminal punch in another workspace or import one through USB. | Raw log reads and retries use the same workspace scope. Scoped imports and auto-mapping check employee eligibility before writing a raw punch or mapping for a known employee. | `HrBiometricRawPunch.php`, `BiometricLogIngestionService.php`, `HrBiometricDeviceController.php`, `HrBiometricPushReceiverController.php`, `AttendancePhase3Test.php` |
| A hardware response collected before a device configuration change could still import logs and update its heartbeat. | Ingestion checks that the terminal is enabled and its configuration version is current under a row lock. Polling failures update the terminal status only for the version that initiated the poll. | `HrBiometricDevice.php`, `BiometricDeviceService.php`, `BiometricLogIngestionService.php`, `BiometricIntegrationTest.php` |
| The mapping dialog loaded every row and offered no search. Sync feedback reported only how many punches the terminal returned. | The dialog loads workspace-scoped pages and searches PIN, card number, employee name, and employee number. It keeps feedback near the mapping actions and offers a keyboard-scrollable table. Sync reports applied, duplicate, unmatched, and failed punches separately from the retrieved count. USB imports reject empty or unparseable exports. | `HrBiometricDeviceController.php`, `HrBiometricPushReceiverController.php`, `DeviceLogSyncResult.php`, `BiometricDeviceManagementPage.tsx`, `hrApi.ts`, `docs/hr-user-guide.md` |
| Shared pagination announced names that omitted the visible Previous and Next labels. | Each button's accessible name starts with the visible label and includes the destination page. Updated the existing shared pagination, payroll, and vehicle tests. | `Pagination.tsx`, `Pagination.test.tsx`, `EmployeePayslipPage.test.tsx`, `PayRunManagementPage.test.tsx`, `VehicleMasterDataPage.test.tsx` |

The mapping list still returns its rows in `data`. It now includes Laravel pagination metadata and keeps search filters in its page links. [Laravel pagination](https://laravel.com/docs/12.x/pagination).

A sync can retain records already committed while its configuration was current. A retry deduplicates those records. The changes require no schema migration.

## Verification

- Regression tests reproduced incorrect employee attribution and acceptance of a stale polling response before the fixes.
- The SQLite HR suite passed 76 tests with 1,308 assertions under `APP_TIMEZONE=UTC`. It covered retries in both workspaces, scoped USB imports, auto-mapping, and stale terminal responses.
- The MariaDB HR profile passed the same 76 tests with 1,308 assertions under `APP_TIMEZONE=Asia/Colombo` on a disposable database.
- The focused frontend suite passed 52 tests in 11 files. TypeScript, ESLint, the production Vite build, PHP Pint on changed files, and `git diff --check` passed.
- Chrome exercised 27 mappings at 320 CSS pixels. It verified page navigation, card search, empty results, keyboard scrolling, Escape to close, and absence of page overflow or failed HR API requests. The final axe-core scan of the dialog reported zero violations in the selected WCAG 2.2 checks.

## Verification gaps

Hardware checks used simulated device responses and a local browser fixture. Installed terminals and production data remain unverified.

## References

- The pagination check followed the guidance that accessible names include visible control labels. [WCAG 2.2 Label in Name](https://www.w3.org/WAI/WCAG22/Understanding/label-in-name.html).

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
