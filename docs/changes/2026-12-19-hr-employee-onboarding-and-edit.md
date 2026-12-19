# Fix employee onboarding and profile editing

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and resolution

The employee creation screen accepted a blank contact as a queued record and gave users no way to correct or remove it. When the API rejected a missing first name, the screen stayed on the related-record tab. The employee editor also reported a successful save after sending an availability change that the profile endpoint ignored.

Employee creation now uses one form with an optional related-record section for each type of data. Each added row remains editable and removable until the profile is submitted. The form opens the section identified by a validation error and associates the error with its field. It uses the existing atomic creation endpoint. Repeated skills, certifications, and licenses return field-specific validation errors before a record is written.

Employee editing opens the existing versioned availability workflow from **Manage availability**. A concurrent profile update keeps the user's draft visible. **Reload employee** asks before discarding the draft and fetches the current version. Edit and Cancel return to the profile section the user opened. Cancel respects the unsaved-changes prompt.

## Files changed

| Area | Files |
| --- | --- |
| Onboarding and profile editing | `EmployeeCreatePage.tsx`, `EmployeeEditPage.tsx`, `EmployeeDetailPage.tsx`, `EmployeeForm.tsx`, `EmployeeCreationDetails.tsx` |
| API and regression tests | `StoreEmployeeWithRelationsRequest.php`, `HrEngineTest.php`, `EmployeeForm.test.tsx` |
| Guidance | `hr-user-guide.md`, `2026-12-07-hr-end-to-end-audit.md` |

## Verification

- The focused SQLite workflow passed two tests with 38 assertions. It checked graph creation, field-specific duplicate rejection before any profile write, and stale-version conflicts.
- The HR, Payroll, Finance, employee tax identity, tenant-isolation, and migration suite passed on SQLite and disposable MariaDB with 179 tests and 6,998 assertions on each engine.
- The HR, Payroll, and shared tabs frontend suite passed 85 tests. TypeScript, scoped ESLint, scoped Pint, the Vite production build, Markdown lint for the updated documents, and `git diff --check` passed.
- Chrome verified creating a synthetic employee with related records, removing a contact, validating and correcting fields, submitting by keyboard, declining to discard an edit, recovering from a real concurrent edit, returning to the same profile section, and recording availability history. The phone and desktop form states passed automated axe WCAG A and AA and document overflow checks.
