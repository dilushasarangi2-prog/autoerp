# Correct employee availability and shift cover eligibility

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

Recording an exception for today's date overwrote ongoing availability. Future dates and timed records could append history without advancing the employee version, which allowed stale requests to add evidence again. The generic staffing lookup ignored recorded exceptions. The vehicle-service lookup could reject a scheduled available day when ongoing availability was unavailable. Cover reallocations could assign an unavailable employee and checked approved leave only on the shift's start date.

An ongoing entry changes the employee's default status. The latest specific-date entry applies on that date, and an overlapping timed block prevents staffing during that period. Both staffing lookups use those rules. The vehicle-service employee and supervisor selectors fetch current results because eligibility can change at a time boundary or after another user records availability. Shift cover checks the full scheduled window in the workspace timezone, including approved leave on the second day of an overnight shift.

Every explicit availability write advances the employee version in the transaction that appends the history row. The profile offers explicit ongoing, daily, and timed entries, paginates history, and retains the draft when a conflicting write requires a reload. Timed blocks entered in the profile have both bounds. Existing API records with a single bound keep their previous interpretation. Stored ongoing statuses and historical rows are retained because earlier daily writes did not reliably record the prior ongoing value.

## Files changed

| Area | Files |
| --- | --- |
| Availability and staffing | `HrEmployee.php`, `EmployeeAvailabilityService.php`, `EmployeeLookupService.php`, `EmployeeQueryService.php`, `ShiftRosterService.php` |
| Profile and selectors | `EmployeeAvailabilityTab.tsx`, `hrApi.ts`, `lookupApi.ts` |
| Regression coverage | `HrEngineTest.php` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The new API regression reproduced the ongoing-status overwrite before the fix. It also checks stale duplicate submissions, daily precedence, invalid time ranges, and inclusive timed boundaries. The overnight cover regression checks both dates and the end boundary.
- The focused HR, Payroll, Finance, employee tax identity, migration, and tenant-isolation suite passed on SQLite and disposable MariaDB with 181 tests and 7,035 assertions on each engine.
- Vitest passed 100 focused HR, Payroll, vehicle-service employee-picker, and business-date tests. TypeScript, scoped ESLint, scoped Pint, and the Vite production build passed.
- Chrome verified one-day exceptions, invalid window feedback, timezone offsets in the submitted window, stale-draft recovery, and history pagination. Visual inspection, horizontal-overflow checks, and automated axe WCAG A and AA checks passed at 320px and 1440px.
- Markdown lint passed for the three changed documents. The repository-wide Markdown run reported issues elsewhere. `git diff --check` passed.
