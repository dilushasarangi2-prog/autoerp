# Uom feature test autoloading

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** [AutoERP](https://github.com/kasunvimarshana/AutoERP)

## Context and objectives

Composer skipped `UnitOfMeasureBlockerTest` because its namespace used `UOM` while the directory uses `Uom`. Matching the directory and neighboring tests restores PSR-4 discovery.

## Changed files

| File | Change |
| --- | --- |
| `tests/Feature/Uom/UnitOfMeasureBlockerTest.php` | Changed the namespace to `Tests\Feature\Uom`. |
| `docs/changes/2026-12-21-uom-test-namespace.md` | Recorded the fix and verification. |

## Verification

- `composer dump-autoload --optimize --strict-psr --no-scripts` passed with `Generated optimized autoload files containing 11501 classes`. The class map includes `Tests\Feature\Uom\UnitOfMeasureBlockerTest`.
- `php artisan test tests/Feature/Uom` reported `22 passed (166 assertions)`.
- `php vendor/bin/pint --test tests/Feature/Uom/UnitOfMeasureBlockerTest.php` returned `{"tool":"pint","result":"passed"}`.
- `git diff --check` passed with no output.
