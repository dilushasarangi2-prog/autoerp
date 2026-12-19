# Show staffing arrangements affected by employment dates

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Shortening employment changed the effective roster without identifying the existing cover or approved swap that needed review. The employee marked absent could still appear without cover, and the other side of an approved swap could remain in effect.

The roster, cover list, and swap list now show which part of an arrangement falls outside employment. Overnight cover and incoming swap hours also check the following day. The API returns warning codes while keeping the employee dates internal. The warning updates when a manager assigns eligible replacement cover. Approval, version, and employment records retain their recorded values.

Existing cover can be edited or removed through the established workflow. Approved swaps with a staffing warning still need a governed resolution workflow that preserves the original approval.

## Files changed

| Area | Files |
| --- | --- |
| Staffing calculation and API | `RosterStaffingIssue.php`, `RosterStaffingIssues.php`, `HrShiftController.php` |
| Roster and staffing screens | `hrTypes.ts`, `StaffingIssueBadges.tsx`, `RosterGridTab.tsx`, `ShiftReallocationsTab.tsx`, `ShiftSwapsTab.tsx` |
| Verification | `ShiftManagementPhase1ATest.php`, `RosterSchedulerPage.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The API test checks both sides of affected arrangements, the overnight boundary, preservation of approval and version, removal of the warning after replacing cover, and omission of employee dates from nested responses.
- The HR, Payroll, Finance, tenant isolation, and migration suite passed 214 tests with 7,689 assertions on SQLite and disposable MariaDB.
- All 88 HR and Payroll frontend tests passed. The roster tests cover warnings on all three screens and continued visibility of the approved status.
- Chrome verified all three screens at 320px and 1440px, including axe WCAG A and AA checks and document width. A manager replaced cover through the form and the warning cleared after the list refreshed.
- TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
