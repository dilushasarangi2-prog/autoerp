# HR attendance on daylight-saving transitions

## Findings and fixes

| Finding | Change | Affected files |
| --- | --- | --- |
| A wall time during a repeated hour could silently select the wrong occurrence. Some terminal imports also moved nonexistent times forward. | Validate the civil time against timezone transitions. Accept qualified instants, require an offset for a repeated wall time, and reject nonexistent times. Check that an instant can round-trip through the current database time representation. | `AttendancePunchTime.php`, `AttendanceCalculationEngine.php`, `AttendanceRegularizationService.php` |
| The attendance file import accepted offsetless repeated times and sorted by local labels. | Allow a UTC offset in the time column, resolve each row during preview and commit, and process records in instant order. Retain the old import identity for the instant that matched its earlier wall-time key. | `BatchAttendanceImportService.php`, `AttendanceManagementPage.tsx`, `AttendancePhase3Test.php` |
| Automatic capture keys could collapse two distinct instants with the same clock label. | Compare the actual instant at the capture method's existing second or minute precision before reusing a generated key. Caller-supplied keys keep their existing behavior. | `PunchData.php`, `AttendanceCalculationEngine.php`, capture adapters under `app/Modules/Hr/Services/Capture/Adapters` |
| Biometric processing accepted unresolved times, and standalone ZKTeco decoding could attach an inferred offset before ingestion. | Preserve wall-clock fields from the standalone SDK. Import valid punches in time order, count unresolved timestamps, and withhold a success response for a push containing unresolved times. Retry of the accepted part remains idempotent. | `ZkTecoSocketAdapter.php`, `BiometricLogIngestionService.php`, `HrBiometricPushReceiverController.php`, `DeviceLogSyncResult.php`, `BiometricCaptureAdapter.php`, `BiometricDeviceManagementPage.tsx`, `hrApi.ts` |
| Session responses dropped the resolved workspace timezone. Correction forms consequently used the browser timezone and offered no way to select a repeated occurrence. | Include the configured timezone in the authenticated profile. Quick corrections and regularization forms use the workspace timezone and ask for an offset only when the entered clock time occurs twice. | `AuthPayloadResource.php`, `AttendanceClockInput.tsx`, `AttendanceManagementPage.tsx`, `businessDate.ts`, `AuthLoginFlowTest.php`, `AttendanceManagementPage.test.tsx`, `docs/hr-user-guide.md` |

The PHP timezone transition API provides the timestamps and offsets used to identify the repeated interval. [PHP timezone transitions](https://www.php.net/manual/en/datetimezone.gettransitions.php).

## Verification

- Reproduced an accepted repeated wall time in attendance preview, a biometric import writing a punch with an unresolved timestamp, a generated key collapsing two capture instants, and a missing timezone in the authenticated profile.
- SQLite passed 120 HR, payroll, and authentication tests with 2,030 assertions under `APP_TIMEZONE=UTC`. The tests cover both occurrences, nonexistent times, repeat-safe capture, unresolved push responses, storage rejection, and sign-in and profile timezone serialization.
- MariaDB passed the same 120 tests and 2,030 assertions under `APP_TIMEZONE=Asia/Colombo` on a disposable database.
- The focused frontend suite passed 58 tests in 10 files. It verified both options in the repeated-clock selector and the offset submitted to the correction endpoint. TypeScript, ESLint, and the production Vite build passed.
- Chrome used a New York workspace with Colombo application storage at 320 CSS pixels. It rejected an ambiguous import row, imported two offset-qualified rows, and saved an 85-minute correction using the selected clock-out offset. The focused axe-core check of the populated correction dialog reported zero violations. Pint and `git diff --check` passed.

## Verification gaps

The schema still stores these instants in zone-less datetime columns interpreted in the configured application storage timezone. Fixed-offset storage preserves both occurrences of a workspace's repeated hour. If the application storage timezone itself repeats an hour, an instant that cannot round-trip is rejected. Existing stored values were preserved. A storage conversion would need the timezone history of installed databases and a compatible migration for retained records.

Installed terminal behavior after an unresolved push and representative production data remain unverified.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
