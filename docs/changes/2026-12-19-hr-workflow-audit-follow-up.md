# Fix HR employee, department, and attendance import workflows

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and changes

Changing a contact detail could fail when the employee's existing department had been deactivated. Profile edits now retain unchanged references and validate new assignments and workspace changes. Department reads supply the saved parent within the active workspace's scope, and edits preserve the parent when its ID is the only saved value available to the form.

Employee-related and master data lists return to the last valid page when a deletion removes the current page. Profile drawers support form submission and cancellation with shared controls. Employee and master data navigation respect the view permissions used by the receiving APIs. The create-only confirmation moves focus as it renders. The header account menu uses its visible contents to provide its accessible name, and the sidebar section headings have stronger contrast.

Attendance import refuses ambiguous employee numbers within the selected scope and carries that scope through the punch write. It batches employee reads and keeps only matches for the imported file. The preview uses responsive cards and tables, paginates the rows, and starts with rows that need correction. Both `employee_number` and the legacy `employee_code` header read the profile's employee number.

Geofence and kiosk lists now use responsive cards on phones and page controls for larger workspaces. Kiosk managers can search for any visible geofence by name or code. The configuration forms have associated labels and show the API's validation messages by field.

## Files

| Area | Files |
| --- | --- |
| Employee data and departments | `EmployeeQueryService.php`, `EmployeeValidationService.php`, `HrDepartmentService.php`, `HrMasterService.php` |
| Attendance import and workspace checks | `AttendanceCalculationEngine.php`, `BatchAttendanceImportService.php`, `HrAttendanceGeofenceController.php` |
| Employee and master data screens | `EmployeeCreatePage.tsx`, `EmployeeEditPage.tsx`, `EmployeeListPage.tsx`, `EmployeeRelationTab.tsx`, `HrMasterDataPanel.tsx`, `useEmployeeRelationCrud.ts` |
| Access and shared layout | `hrRouteEntitlements.ts`, `hrNavigation.ts`, `AppHeader.tsx`, `Sidebar.tsx` |
| Attendance screens and client | `AttendanceManagementPage.tsx`, `AttendanceImportTab.tsx`, `GeofencesAndKiosksTab.tsx`, `hrApi.ts` |
| Regression coverage | `HrEngineTest.php`, `AttendanceCaptureAndAnomalyTest.php`, `AttendanceManagementPage.test.tsx`, `EmployeeWorkspace.test.tsx`, `hrAccessIntegration.test.ts`, `AppHeader.test.tsx` |
| Guidance and audit evidence | `hr-user-guide.md`, `2026-12-19-hr-workflow-audit.md` |

## Verification

- The HR, Payroll, migration-baseline, and historical-retention profile passed 221 tests and 5,647 assertions on each of SQLite and disposable MariaDB.
- The HR, Payroll, shared tabs, and application header frontend suites passed 106 tests across 15 files. TypeScript, scoped ESLint, and the Vite production build passed.
- Chrome checked 30 route layouts and 76 section states across 320 px and 1440 px viewports. The scans found no axe WCAG 2.0 or 2.1 A/AA violations or document overflow. The rehearsal also saved a department edit, configured a geofence and kiosk, and completed an attendance import.
- HR Pint, Markdown lint for the new records, and `git diff --check` passed.
