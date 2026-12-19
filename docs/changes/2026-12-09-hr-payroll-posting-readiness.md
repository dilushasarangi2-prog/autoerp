# Payroll approval and posting readiness

Payroll approved calculations with no payslips and calculations whose payslips produced no journal amounts. Finance would then reject posting. Staff had to reverse the approval before they could settle the run and close the period.

| Files | Change |
| --- | --- |
| `PayRunExecutionService.php` | Check for saved payslips and positive payroll or employer contribution amounts under the existing write locks at approval and posting. Preserve an unapproved calculation for review or cancellation. Guide staff to reverse an older approval that cannot post. |
| `PayrollPayRunController.php`, `payrollTypes.ts`, and `PayRunManagementPage.tsx` | Show the backend's recovery instructions beside the available actions. An older reversed run with no payslips has no replacement action. A valid zero-net run remains available for posting. |
| `PayrollEngineTest.php`, `PayrollApiTest.php`, and `PayRunManagementPage.test.tsx` | Cover the rejected transitions, preserved state, older approval recovery, list and detail responses, and the posted journal when deductions account for the full gross pay. |
| `docs/hr-user-guide.md` and `docs/notes/2026-12-07-hr-end-to-end-audit.md` | Describe how to review, recalculate, cancel, or reverse the run. |

The change requires no schema migration. Finalized runs and previously recorded journals keep their values.

## Verification

- Both regressions failed before the fix because approval succeeded. The SQLite HR, payroll, Finance, and architecture profile then passed 226 tests with 5,935 assertions. The MariaDB HR, payroll, and Finance profile passed 216 tests with 5,888 assertions. The MariaDB test database was dropped and its server shut down cleanly.
- The HR and payroll frontend and Finance accounting-period profile passed 61 tests in ten files. The focused TypeScript, ESLint, and Pint checks, production frontend build, and `git diff --check` passed. Eleven of thirteen project-wide TypeScript batches passed. The two batches containing application entry points exhausted the compiler heap.
- Chrome verified an empty calculation, a zero-amount payslip, both cancellations, reversal of an older empty approval, and closure after the runs were settled. It then approved and posted a run whose deduction equaled gross pay. Four checked states at 320 or 1440 CSS pixels had zero axe violations and no horizontal overflow. The saved journal balanced at 3,500.00, and the recovered runs had no journal entries.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
