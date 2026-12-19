# HR compensatory off approval evidence

## Context

A manager could approve a pending compensatory off claim after its source attendance was corrected. In a disposable database, the approval credited 0.75 days after the attendance status changed to absent and the worked minutes dropped to zero. The API regression reproduced the same successful approval.

| Files | Changes |
| --- | --- |
| `LeaveManagementService.php` and `HrLeaveController.php` | Claim submission and approval share the same attendance checks. Approval verifies the employee, worked date, linked record, and holiday or rest-day eligibility under the decision transaction. The workspace-scoped claim and its expected version are checked before any balance changes. |
| `LeaveManagementService.php` | Approval locks the tenant before the employee, matching the attendance write order. A pending claim created before attendance links were recorded can use qualifying attendance for the exact employee and date. Approval records that link. Rejection remains available when attendance is invalid. |
| `LeaveManagementService.php` and `docs/hr-user-guide.md` | An issued compensatory off balance relies on the `COMP_OFF` code and its paid and compensatory settings for spending and expiry. The leave type keeps those settings once balances exist. The display name remains editable. Approval locks the leave type while issuing credit. |
| `LeaveManagementService.php` and `docs/hr-user-guide.md` | A workspace-specific type could leave another workspace's employee with a credit that could never be spent. Approval checks the employee's effective workspace before crediting a balance. Shared types continue to support any workspace. |
| `CompOffClaimsTab.tsx` and `docs/hr-user-guide.md` | The claims list uses the responsive layout and date formatting used by leave requests. Decision failures appear beside the claim, and the decision buttons disable while a save is pending. |
| `LeaveManagementPhase2Test.php`, `HrEngineTest.php`, and `LeaveManagementPage.test.tsx` | Tests cover corrected attendance, workspace scope, a stale retry, exact balance credit, legacy attendance links, and row-level action feedback. |

## Verification

- The new API regression failed before the fix because approval returned HTTP 200. The focused comp-off suite then passed three tests with 44 assertions.
- The focused frontend suite passed 47 tests in nine files.
- The HR and payroll suite passed 112 tests with 1,972 assertions on SQLite and MariaDB after the approval evidence fix. MariaDB ran in Asia/Colombo. TypeScript, ESLint, and the production Vite build passed.
- A disposable SQLite check reproduced that renaming the leave type prevented an approved 0.75-day credit from expiring. A second reproduction credited 0.75 days using a leave type the employee's workspace could neither see nor use. Both API regressions failed before remediation. The focused SQLite suite then passed five tests with 68 assertions, covering restricted edits, a display-name change, expiry, and approval in the configured workspace.
- With all comp-off changes in place, the HR and payroll suite passed 113 tests with 1,989 assertions on both SQLite and MariaDB. Pint on changed files and `git diff --check` passed.
- Before the subsequent roster deletion change, the full SQLite backend suite passed 1,760 tests with 19,220 assertions. The local scheduler registered hourly comp-off expiry and the daily HR attendance and entitlement commands.
- The full frontend suite passed 862 tests in 192 files.
- The final approval path uses MariaDB row locks to retain the current attendance and leave type until the decision commits. [MariaDB row-lock documentation](https://mariadb.com/docs/server/reference/sql-statements/data-manipulation/selecting-data/for-update)
- Chrome used the keyboard to attempt approval of corrected attendance, displayed the error in the claim row, approved a valid claim, and rejected the unsupported claim. At 320 CSS pixels, the actions fit without horizontal document scrolling. At 1,440 CSS pixels, the wide table rendered. The focused axe-core scan reported zero WCAG violations.

## Verification gaps

The review applies to pending claims. Reconciliation of already approved credits against corrected historical attendance, a renamed type, or a type assigned to another workspace requires source records and an authorized adjustment workflow. Unlinked pending claims use the current qualifying attendance for their recorded date.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
