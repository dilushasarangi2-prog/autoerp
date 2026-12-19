# HR compensatory off leave type configuration

The leave type API accepted arbitrary compensatory types and settings. Claim approval, credit use, and scheduled expiry use the paid `COMP_OFF` type. The regression reproduced the API returning HTTP 201 for a compensatory type with an unsupported code.

`LeaveManagementService.php` validates the exact reserved code and its paid and compensatory settings on creation and configuration changes. Leave types with recorded balances keep their credit classification. Existing custom types can receive display edits or an explicit classification repair. The change preserves recorded balances and claim history.

`LeaveTypesTab.tsx` and `hrConstants.ts` configure the paid and compensatory settings when the administrator enters `COMP_OFF`. The form keeps those settings visible, explains their purpose, and sends the code on edits that change it.

## Verification

- The regression initially received HTTP 201 for an invalid configuration. `LeaveManagementPhase2Test.php` covers unsupported and incorrectly cased codes, missing or incompatible flags, historical display edits, explicit repair, and protection of a regular leave type with an existing balance.
- The SQLite HR, payroll, and migration suite passed 128 tests with 2,185 assertions. The MariaDB HR and payroll suite passed 126 tests with 2,160 assertions on a disposable database.
- The HR and payroll frontend suite passed 54 tests in nine files. `LeaveManagementPage.test.tsx` verifies the configuration displayed and submitted by the form.
- Chrome saved the paid `COMP_OFF` configuration through the live API and verified the persisted settings. The form at 320 CSS pixels and the saved list at 1440 CSS pixels had zero axe violations and no horizontal page or dialog overflow. The production build, full pinned TypeScript check, focused ESLint, Pint, and `git diff --check` passed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
