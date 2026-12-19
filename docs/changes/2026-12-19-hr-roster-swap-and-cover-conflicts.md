# Protect agreed shift swaps and overnight cover

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Approval could give an employee a shift that overlapped a scheduled shift on the following date. Cover could create the same overlap or take precedence over one side of a previously approved swap. A swap request could also offer hours from an existing cover reallocation, leaving the original cover record in place.

Swap requests and approvals now validate each incoming shift against the employee's recorded availability, approved leave, and effective shifts on adjacent dates. Cover uses the same adjacent-date overlap check and rejects a same-date conflict with either side of an approved swap. Existing cover duties use the cover workflow for changes. A shift ending at the next shift's start is allowed. These checks run under the existing participant locks and apply to new scheduling decisions. Normal same-day roster assignments can still be overridden by a cover reallocation.

The cover form uses the roster's participant search and excludes the employee already selected in the opposite role. Scheduling errors keep the entered details available for correction. The create response includes the initial edit version. A version conflict lets the manager load the saved arrangement before editing again. The list uses the same table and mobile cards as the rest of HR, orders records consistently when dates match, and cancels superseded filter requests.

## Files changed

| Area | Files |
| --- | --- |
| Scheduling | `HrShiftController.php`, `HrShiftSwap.php`, `ShiftRosterService.php` |
| Cover workflow | `ShiftReallocationsTab.tsx` |
| Regression coverage | `ShiftManagementPhase1ATest.php` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The new regression reproduced a manager approving an overnight swap that overlapped the employee's next shift. Coverage includes overnight overlap, an exact handoff, both roles in an approved swap, the initial edit version, and preserving cover duties during swap requests.
- The integration and architecture runs passed 192 tests and 7,276 assertions each on SQLite and disposable MariaDB. The runs included HR, Payroll, Finance, employee tax identity, roster APIs, tenant isolation, and migration integrity.
- Chrome verified roster-authorized employee search, duplicate participant exclusion, rejection and correction of a real overnight overlap, stale-version recovery, and removal. The cover dialog and list passed visual inspection, axe WCAG A and AA checks, and horizontal-overflow checks at 320px and 1440px.
- The focused frontend suite passed 100 tests. TypeScript, scoped ESLint and Pint, Markdown lint for the three changed documents, the production build, and `git diff --check` passed.
