# HR biometric queue, diagnostics, and log import

## Findings and fixes

| Finding | Change | Affected files |
| --- | --- | --- |
| A queued poll could use a different address or device configuration from the one selected when it was requested. | New jobs carry the terminal configuration version. The worker skips a disabled terminal, a terminal that no longer supports polling, or a superseded configuration. Existing queue payloads can still be deserialized. | `SyncBiometricDeviceJob.php`, `HrBiometricDeviceController.php`, `AttendancePhase3Test.php` |
| Retrying device logs loaded every unmatched or failed punch ID into memory. On a large backlog, offset pagination would skip rows as processed punches leave the eligible set. | Read 100 candidate stamps at a time. Each batch resumes after the previous punch time and ID, with an upper ID bound set at the start of the retry. The transaction rechecks workspace, status, and attendance linkage before processing each punch. | `BiometricLogIngestionService.php`, `BiometricIntegrationTest.php` |
| ADMS diagnostics could call a stale terminal online and treat the act of viewing diagnostics as a heartbeat. An authenticated command poll did not update last contact. | Use the latest authenticated ADMS heartbeat or sync timestamp. Record successful command polls under the current terminal configuration and leave passive diagnostics read-only. Webhook diagnostics show the latest received event. | `ZkTecoPushAdapter.php`, `GenericWebhookAdapter.php`, `BiometricDeviceService.php`, `HrBiometricPushReceiverController.php`, `BiometricIntegrationTest.php` |
| USB exports treated overtime states as automatic punches and both text adapters could silently interpret malformed state text as a clock-in. | Use one text parser for USB and ADMS. Preserve overtime states, reject malformed code fields, accept the optional UTF-8 BOM and PIN/time header, and count skipped rows in USB upload results. Re-uploading a legacy overtime row deduplicates against the original file entry, and retrying an unapplied row reads the original overtime direction. | `ZkTecoTextLogParser.php`, `ZkTecoPushAdapter.php`, `UsbImportAdapter.php`, `DeviceLogSyncResult.php`, `HrBiometricPushReceiverController.php`, `BiometricLogIngestionService.php`, `AttendancePhase3Test.php`, `BiometricIntegrationTest.php` |
| The USB dialog could hide import errors behind the modal and offer uploads without sync permission. Push diagnostics displayed simulated latency and clock data. | Give the file input an explicit label, show validation beside the upload, and show the action for enabled USB devices when the user can sync. Display contact evidence for push devices and actual measurements when a polling adapter provides them. | `BiometricDeviceManagementPage.tsx`, `docs/hr-user-guide.md` |

Processed punches retain their original raw records and attendance links. Previously applied punches retain their original attendance result. These changes require no schema migration.

## Verification

- The new regressions reproduced a queued job contacting the terminal's new address, a stale ADMS heartbeat reporting the device online, and a text import accepting malformed code fields.
- The full SQLite backend suite passed 1,751 tests with 19,082 assertions before the final legacy overtime fixes. The final HR runs below cover those fixes on both engines.
- The final SQLite HR suite passed 81 tests with 1,354 assertions under `APP_TIMEZONE=UTC`. It covered a serialized job, two retry batches with timestamp ties, authenticated ADMS contact, both text parsers, mixed and invalid USB uploads, and legacy overtime deduplication and retry.
- The final MariaDB HR profile passed the same 81 tests with 1,354 assertions under `APP_TIMEZONE=Asia/Colombo` on a disposable database.
- The full frontend regression suite passed 860 tests in 192 files. TypeScript, ESLint, the production build, PHP Pint, and `git diff --check` passed.
- Chrome exercised offline ADMS diagnostics, upload validation, retry from within the upload dialog, and mixed-file counts at 320 CSS pixels. Axe-core reported zero violations in the selected WCAG checks of the diagnostics and upload validation dialogs.

## Open finding

A synthetic test reproduced a historical attribution gap. The attendance engine accepted an authorized punch dated before a former employee's resignation. A USB punch with the same employee, time, and existing PIN mapping was instead staged as unmatched, because biometric mapping filtered by the employee's present status.

## References

- The vendor manual lists the attendance state codes, including 4 for overtime in and 5 for overtime out. [ZKTeco BioTime 8.0 user manual](https://zktecoma.com/wp-content/uploads/2020/11/Biotime8.0UserManual-V3.0-20200908.pdf#page=93).

## Verification gaps

Device checks used simulated endpoints and a local tenant fixture. Installed terminals and representative production data remain unverified.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
