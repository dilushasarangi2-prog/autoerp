# HR shift swap actions and participant lookup

The swap list displayed peer and withdrawal buttons based on status alone. The request form used the employee-directory lookup, which could block an employee with roster access from making an eligible request. `HrShiftController.php` now returns the actions available to the signed-in actor for each request. `ShiftSwapsTab.tsx` displays those actions and uses the server's request eligibility for the new-request button.

The swap participant lookup is scoped to active employees in the workspace and returns only the employee ID, number, and display name. For a requester without shift management permission, it returns only active records linked to the signed-in account. Both roster request forms use this lookup. Affected files include the HR routes, `EmployeeQueryService.php`, `hrApi.ts`, and `EmployeeLookupSelect.tsx`.

The request, peer response, and withdrawal paths recheck account ownership while the relevant employee records are locked. Manager review continues through the shift-management permission and existing expected-version check. The withdrawal status rule is shared by the server action list and the mutation service.

## Verification

- The expanded authorization regression initially failed because the swap list lacked per-actor action data. It now covers requester, peer, manager, and unlinked viewer responses, a workspace-limited participant search, and direct rejection of unauthorized peer and withdrawal requests.
- The SQLite HR, payroll, and migration verification passed 127 tests with 2,170 assertions. The MariaDB HR and payroll suite passed 125 tests with 2,145 assertions on a disposable database.
- Chrome signed in to four separate accounts. A roster-only requester selected their own record and a peer through the scoped lookup, a roster-only peer accepted the request, and a manager approved it. An unlinked viewer read the pending request. The requester, peer, and viewer states at 320 CSS pixels and the manager state at 1440 CSS pixels had zero axe violations and no page overflow. The production Vite build and Pint passed.
- The full frontend suite passed 868 tests in 192 files. The full pinned TypeScript compiler check, focused ESLint, and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
