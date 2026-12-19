# HR shift swap schedule tenant identity

The full backend run found that the new swap schedule table lacked the tenant-qualified identity key required by `TenantIsolationArchitectureTest.php`.

The unshared `2026_12_08_000002_create_hr_shift_swap_schedules_table.php` creation migration now defines the named unique key on `id` and `tenant_id`. The existing one-to-one link and composite foreign key to the parent swap continue to enforce ownership and retained schedule history. No history was rewritten.

## Verification

- The tenant isolation, migration baseline, and historical retention checks passed 10 tests with 47 assertions after the correction.
- The final SQLite HR, payroll, and architecture profile passed 140 tests with 2,287 assertions. The MariaDB HR and payroll profile used a fresh database and passed 130 tests with 2,240 assertions.
- The complete 1,778-test SQLite run reported one architecture failure covering both newly introduced source tables. After adding the two keys, the full unit suite passed 140 tests with 594 assertions. The complete backend suite was run before the schema correction.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Phone](tel:+94713525253)
