# Confirm employee creation and refresh status lists

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

Employees could be created by a user whose permissions did not allow opening the new profile. Changing an employee's status also left the row on a filtered page where it no longer belonged.

The create page confirms the saved employee in place for users with create-only access. Users with view access still go to the employee profile. Status changes refresh the active filters and move to the last available page if the current page disappears. Version conflicts refresh the saved rows, and the list announces successful status changes.

## Files

| File | Change |
| --- | --- |
| `EmployeeCreatePage.tsx` | Confirm a successful save for create-only users and offer a new form or the dashboard. |
| `EmployeeListPage.tsx` | Refresh the list after a status mutation, recover pagination, and announce results. |
| `EmployeeWorkspace.test.tsx` | Cover both creation paths, focus on confirmation, and filtered pagination after deactivation. |

## Verification

- `npm.cmd run typecheck` passed. The initial run found a missing `name` in the employee fixture, which was added before the rerun.
- ESLint passed for the three employee workspace files.
- `npm.cmd test -- resources/js/modules/hr resources/js/modules/payroll` passed all 96 tests across 13 files.

## Maintainer

- Lead Architect & Developer: Kasun Vimarshana
- Email: <kasunvmail@gmail.com>
- Phone: +94713525253
- Repository: <https://github.com/kasunvimarshana/AutoERP>
