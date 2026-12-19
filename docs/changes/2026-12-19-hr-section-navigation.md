# Make HR and payroll sections easier to reach

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

At 320 CSS pixels the employee profile had 246 pixels of visible space for a tab strip 1,141 pixels wide. Roster, attendance, leave, and payroll setup also required horizontal scrolling to find sections. The profile’s **Review licenses** quick action opened the section while its tab remained outside the visible strip and focus stayed on the quick action.

These five workspaces now use the same labeled section picker on phones and keyboard-operable tabs on wider screens. The desktop tabs wrap to keep every label visible. Employee profile quick actions move focus to the section control. Each employee panel stays linked to its tab while its contents load. [W3C tabs guidance](https://www.w3.org/WAI/ARIA/apg/patterns/tabs/)

The section is recorded in the URL, so links, reload, and browser history restore the requested section. Unrelated query parameters are preserved. Attendance and payroll setup only resolve a requested section if it is available to the current user. The employee profile keeps its on-demand loading and retains opened sections when users switch among them.

## Files changed

| Area | Files |
| --- | --- |
| Shared controls | `Tabs.tsx`, `usePageTab.ts` |
| HR workspaces | `EmployeeDetailPage.tsx`, `AttendanceManagementPage.tsx`, `RosterSchedulerPage.tsx`, `LeaveManagementPage.tsx` |
| Payroll setup | `SalaryStructurePage.tsx` |
| Regression and guidance | `AttendanceManagementPage.test.tsx`, `LeaveManagementPage.test.tsx`, `RosterSchedulerPage.test.tsx`, `hrPayrollBusinessDateDefaults.test.tsx`, `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The focused frontend suite passed 83 tests. It covered restoring a section from browser history, preserving other query parameters, keeping unauthorized attendance sections out of navigation, and the existing HR, payroll, and shared tabs behavior.
- The full frontend suite passed 896 tests in 194 files before the final desktop-only wrapping change. The focused suite passed again after that change.
- A separate Chrome sweep rendered 22 HR and Payroll routes and master-data views at 320 px and 1440 px. It found no document-level horizontal overflow or automated axe WCAG A and AA violations across 44 states. The legacy attendance QR opened the kiosk and cleared its token fragment.
- The final navigation build passed 45 Chrome checks, including all 34 phone sections, keyboard navigation and visible tabs at 768 px and 1440 px, employee shortcut focus, and an intentionally delayed profile panel. Axe reported no WCAG A or AA violations in those states.
- TypeScript, scoped ESLint, the Vite production build, and `git diff --check` passed.
