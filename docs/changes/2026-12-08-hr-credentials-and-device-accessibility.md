# HR credential and biometric-device accessibility

## Findings

- A populated **Badges & Credentials** table scrolled horizontally without an accessible scroll region. At narrow widths, the credential type, value, status, expiry, and actions were difficult to read together.
- The issue and status dialogs used labels without a connection to their controls. The component test could not locate the credential type by its accessible name before remediation.
- The credentials list displayed only the newest page of results and offered a status change for permanently revoked credentials.
- A credential expiring at 23:59:59 in New York was stored with the server timezone's clock time. In the Colombo test environment, the badge expired ten and a half hours early.
- Biometric device codes in the populated list had a 2.63:1 contrast ratio against white. WCAG AA calls for at least 4.5:1 for this text size. [W3C minimum contrast guidance](https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html)
- Chrome also captured a low-contrast frame when an enabled button was still transitioning from its disabled opacity.

| Files | Changes |
| --- | --- |
| `EmployeeCredentialTab.tsx` and `hrApi.ts` | Keep credential values and controls together in stacked rows on narrow screens and use a table on wide screens. Both dialogs use the shared labelled controls. The list pages through credential history and limits status changes to credentials the server permits. |
| `EmployeeCredentialTab.tsx` and `HrAttendanceCredentialController.php` | Send the chosen expiry date with the workspace offset and preserve the resulting instant in storage. |
| `BiometricDeviceManagementPage.tsx` | Gives device codes higher contrast in both themes and wraps long codes. |
| `Button.tsx` | Applies changes in opacity immediately, so enabled controls use their full contrast. Color transitions respect the reduced-motion preference. |
| `AttendanceManagementPage.test.tsx` and `AttendanceCaptureAndAnomalyTest.php` | Verify the registration payload, pagination, permanent revocation, and the persisted expiry instant. |

## Verification

- The focused HR and payroll frontend suite passed 50 tests in nine files.
- The full frontend suite passed 865 tests in 192 files.
- The offset regression reproduced the wrong expiry in SQLite. After remediation the attendance capture and anomaly suite passed 14 tests with 136 assertions.
- The final HR and payroll backend suite passed 121 tests with 2,050 assertions on SQLite and MariaDB. The MariaDB profile used the Asia/Colombo timezone.
- Chrome registered and revoked a synthetic badge using the keyboard and confirmed that its long barcode and actions fit at 320 CSS pixels. Chrome checked the desktop credential table at 1,440 pixels. Axe reported zero violations across seven populated views and dialog states after the fixes. [W3C reflow guidance](https://www.w3.org/WAI/WCAG22/Understanding/reflow.html)
- ESLint, Pint, the production build, and the Git whitespace check passed. The production build passed with reduced process-local memory settings after Windows exhausted the paging file.
- The repository's TypeScript compiler passed against the changed frontend files and their dependencies. Its whole-project process exhausted available Windows memory.
- An isolated TypeScript 7.0.2 check covered the whole project and reported seven diagnostics in platform administration and vehicle rental. The pinned TypeScript 6.0.3 compiler checked the same seven files successfully. The repository's pinned compiler remains the project gate. [TypeScript 7 compiler announcement](https://devblogs.microsoft.com/typescript/announcing-typescript-7-0/)

## Remaining verification

Historic expiry timestamps were stored without the original input offset. Verifying when an existing badge was intended to expire requires the issuing workspace and the original expiry date.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
