# HR shift swaps keep the agreed hours

Shift swaps stored the two template IDs. When a dated assignment changed the scheduled hours, approval could accept the changed assignment and the approved roster could revert to template hours. The regression reproduced an approval succeeding after a peer's clock-out moved from 06:00:30 to 07:30:30.

`ShiftRosterService.php` records both resolved clock ranges and their next-day flags in the same transaction as the new request. Manager approval checks the current offers against those recorded hours under the participant locks. Both roster resolvers use the agreed hours after approval, even after the underlying assignments or template change. `ShiftHoursData.php` compares minute and second representations consistently.

`HrShiftSwap.php`, `HrShiftSwapSchedule.php`, and the `create_hr_shift_swap_schedules` migration add a one-to-one, tenant-bound record with model guards against updates and deletes. Existing swap rows keep their template-based history. The original offer times of earlier swaps require independent source records because they were never stored. Laravel supports eager loading a one-to-one related record with its parent. [Laravel Eloquent relationships](https://laravel.com/docs/12.x/eloquent-relationships#one-to-one)

The Shift Swaps tab shows each offer's person, date, clock range, and next-day end in the list and in the peer and manager confirmation dialogs. Narrow rows keep both offers and their actions in view. Manager notes render from the field returned by the API, and badges use the shared colors for pending, approved, and rejected states. The tab cancels stale filter requests. Relevant files include `HrShiftController.php`, `hrTypes.ts`, and `ShiftSwapsTab.tsx`.

## Verification

- The SQLite HR, payroll, migration baseline, and historical retention suite passed 127 tests with 2,152 assertions. `ShiftManagementPhase1ATest.php` verifies that approval rejects a changed offer, succeeds once the agreed offer is restored, and retains the approved hours through later edits. It also verifies the individual and bulk roster results for an earlier approval.
- The MariaDB HR and payroll suite passed 125 tests with 2,127 assertions on a disposable database under `APP_TIMEZONE=Asia/Colombo`.
- SQLite migration, rollback, and reapply preserved a pre-upgrade approved swap in a dedicated fixture.
- The HR and payroll frontend suite passed 52 tests in nine files. `RosterSchedulerPage.test.tsx` verifies recorded clock ranges in the list and manager confirmation, approval with the expected version, and the display of the manager's saved notes.
- Chrome created a new swap, accepted it as the peer, recorded the manager approval, and verified both precise shifts on the live roster. At 320 CSS pixels, both offers and the review actions fit the list without internal scrolling. The final list and request dialog passed the desktop and mobile layout checks, with zero axe violations in the scanned states.
- The production Vite build, focused TypeScript, ESLint, Pint, and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
