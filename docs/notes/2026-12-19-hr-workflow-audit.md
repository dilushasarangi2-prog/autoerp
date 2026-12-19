# HR workflow audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope

The follow-up started from `086eeed50` on `worktree-0.0.8`. The live route inventory found 216 HR API routes across 19 controllers. The source inventory included 54 HR migrations and 69 HR frontend source and test files. The review followed service-provider registration, authorization and workspace scope, request validation, persistence and audit records, console commands and workers, and the React workspaces. Payroll was included where it consumes HR records or protects an employee from deletion.

Earlier findings and rehearsals are recorded in the [HR end-to-end audit](2026-12-07-hr-end-to-end-audit.md). The verification runs below use the current source and separate disposable databases.

## Workflows reviewed

| Workflow | Evidence examined |
| --- | --- |
| Employee and master data | Employee onboarding, profile and related-record writes, employee and master lookups, active and historical references, roles, private supporting files, and tax-identity audit revisions. `HrEngineTest`, `HrPermissionBoundaryTest`, `HrRateMutationBoundaryTest`, `EmployeeBlockerTest`, and `EmployeeTaxIdentityTest` cover those boundaries. |
| Roster and staffing | Shift templates and breaks, holidays, assignments, rotations, swaps, cover, participant scopes, and finalized employment and roster history. `ShiftManagementPhase1ATest`, `HrEngineTest`, and the roster frontend suite cover effective schedules and write conflicts. |
| Attendance | Daily records, clocking methods, date and timezone handling, anomaly review, regularization, finalization, CSV and Excel import, kiosks, and geofences. `AttendancePhase3Test`, `AttendanceCaptureAndAnomalyTest`, `HrEndToEndAuditTest`, and the attendance frontend suite cover these paths. |
| Leave and compensatory off | Leave types, policies, accrual and carry-forward, requests and supporting documents, cancellation, eligibility, compensatory off, and payroll consumption. `LeaveManagementPhase2Test`, `HrEngineTest`, and the leave frontend suite cover the workflows. |
| Biometric attendance | Device configuration and mapping, six protocol adapters, push and polling ingestion, deduplication, retry, and attendance generation. `BiometricAdapterTest`, `BiometricIntegrationTest`, and attendance tests use synthetic responses and punches. |
| Processing and history | Scoped employee and payroll relationships, scheduled attendance and entitlement maintenance, tenancy and permission boundaries, migration coverage, and retention constraints. The SQLite and MariaDB runs include the HR and Payroll module tests and the migration and historical retention checks. |

## Findings

| Status | Finding |
| --- | --- |
| Resolved | Employee edits preserve an unchanged inactive department without allowing that department to be newly assigned. Changing workspaces still validates the effective references. |
| Resolved | Department reads include the parent relationship within the active workspace's scope. The editor retains an existing parent ID when saving other fields. |
| Resolved | Employee-related and master data lists recover after a page disappears. Related-record actions and forms use the shared responsive controls. |
| Resolved | The employee editor requires both employee permissions before loading a profile. Master data navigation follows the list API's view permission. |
| Resolved | Attendance import rejects ambiguous employee numbers, forwards the active workspace to the punch write, and shows paginated validation with the invalid rows first. |
| Resolved | The create-only employee confirmation receives focus when it renders. The shared account disclosure uses its displayed name and initials, and sidebar section headings have stronger contrast. |
| Resolved | Geofences and kiosks use responsive lists, pagination, and labeled forms. The kiosk form looks up geofences by name or code across the active workspace. |

## Verification

- The audit profile passed 221 tests with 5,647 assertions on both in-memory SQLite and disposable MariaDB. The filter selected HR, Payroll, migration-baseline integrity, and historical retention.
- The HR, Payroll, shared tabs, and application header frontend suites passed 106 tests across 15 files. TypeScript, scoped ESLint and Pint, and the production build passed.
- Chrome checked 30 route layouts and 76 section states at 320 px and 1440 px. It also checked a department parent's retention after editing, geofence and kiosk setup, and attendance import preview and commit. The checked states had no axe WCAG 2.0 or 2.1 A/AA violations or document-level horizontal overflow.

## Deployment evidence and decisions

- **Verification gap.** The biometric adapters were exercised with test responses. Physical terminals, installed firmware, network routing, production worker scheduling, and deployment configuration require the deployment environment.
- **Decision required.** A governed employee transfer between workspaces still needs an approved effective-date and handoff rule for the employer, leave, attendance, and payroll. An ordinary employee profile edit cannot serve as the transfer workflow. The retained roster history and the outstanding source requirements are documented in the [earlier audit](2026-12-07-hr-end-to-end-audit.md).
