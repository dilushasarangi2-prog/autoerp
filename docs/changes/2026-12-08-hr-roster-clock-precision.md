# HR roster clock precision

The shift, break, and assignment editors discarded seconds when loading saved times. Saving an unrelated change could overwrite a precise start or end time. `ShiftsAndBreaksTab.tsx` and `ShiftAssignmentsTab.tsx` use the recorded value in controls that accept seconds. Time fields have full-width rows on narrow screens.

`formatShiftTime.ts` displays seconds when they are nonzero. The roster, shift and break lists, assignment and swap views, and shift lookup use the same display format. The existing API accepts both whole-minute and whole-second values.

## Verification

- The HR and payroll frontend suite passed 51 tests in nine files. `RosterSchedulerPage.test.tsx` verifies that the shift, break, and assignment editors submit their original clock precision on update.
- Chrome saved precise shift, break, and assignment times through the real API on a disposable SQLite fixture. A second save preserved those times, and the current roster displayed the assignment's exact clocks. All three editors had zero axe violations and no dialog overflow at 320 CSS pixels.
- The Vite production build, focused TypeScript and ESLint checks, and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
