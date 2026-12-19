# Check overnight handoffs when employment dates expand

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Moving a joined date earlier or extending the last employment day could bring a previously excluded shift into effect and create an overnight overlap. Clearing an employment boundary and entering a later last day during termination could produce the same result.

Employee profile and status writes now compare the effective roster over the newly included dates and the adjacent handoffs. The check uses the existing roster resolver for assignments, cover, and approved swaps. It runs under the employee lock in the same transaction as the profile update or status and history writes. The API reports the overlapping dates on the employment field that opened the range.

The employment status dialog focuses the rejected date and shows the handoff once beside the field. It keeps the entered date and reason available for correction. The employee form keeps its error summary below the fixed header when it receives focus.

## Files changed

| Area | Files |
| --- | --- |
| Employee lifecycle and roster validation | `EmployeeUpdateService.php`, `EmployeeStatusService.php`, `ShiftRosterService.php` |
| Employee forms | `EmployeeDetailPage.tsx`, `EmployeeForm.tsx` |
| API regression coverage | `ShiftManagementPhase1ATest.php` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The employee API regression reproduced an accepted overlapping shift after extending employment. Tests cover both boundaries, clearing a date, existing cover, profile and status version rollback, an accepted change after correcting the handoff, and exactly one history record on successful termination.
- The HR, Payroll, Finance, tenant isolation, and migration suite passed 211 tests with 7,618 assertions on SQLite and disposable MariaDB.
- Fourteen focused HR backend tests passed with 164 assertions. Chrome verified rejected profile edits and termination, focus on the error, draft recovery, and successful correction. The employee form and status dialog passed axe WCAG A and AA checks and had no horizontal overflow at 320px and 1440px.
- All 86 HR and Payroll frontend tests passed. TypeScript, scoped ESLint and Pint, the production build, Markdown lint, and `git diff --check` passed.
