# Consolidated owner accounts for Vehicle Rental

## Context and objectives

The supplied October statement covers six vehicles belonging to one supplier. Staff needed a closing position across those vehicles and a printable explanation for one owner. The [audit and usage guide](../notes/2026-12-21-consolidated-owner-account-audit.md) records the source review, arithmetic and remaining risks.

**Vehicle Rental → Reports → Owner Balance Review** and **Owner Statement of Accounts** now support **Group by → Owner (combined vehicles)**. The default remains Vehicle. Existing URLs, permissions and report types continue to work. The API accepts `group_by=owner` or `group_by=vehicle` only for `balance_review` and `owner_copy`. The owner copy still requires one supplier and owner agreement view access. Staff can use an agreement to identify the supplier even without supplier lookup access.

The report reads posted rental evidence in the current tenant and organization. Opening plus signed net documents, reversals and applied payments determines closing. A separate presentation shows charges before document deductions, withholding and credits. Those components never change the closing a second time. No data, schema, configuration, access grants or posting rules changed.

## Modified and created files

| File | Responsibility |
| --- | --- |
| `app/Modules/VehicleRental/Enums/OwnerAccountGrouping.php` | Name the supported groupings. |
| `app/Modules/VehicleRental/Http/Requests/OwnerDisbursementReportRequest.php` | Restrict grouping to the two supported report types. |
| `app/Modules/VehicleRental/Services/RentalAccountStatementService.php` | Group by owner and currency, distinguish incomplete records, combine allocated voucher shares and preserve the authoritative net balance. |
| `app/Modules/VehicleRental/Services/RentalReportDocuments.php` | Use the same adjustment predicate for deduction totals and detail. |
| `app/Modules/VehicleRental/Services/RentalFinancialReportTables.php` | Build the staff reconciliation columns and grouped statement sections for all output formats. |
| `resources/views/reports/vehicle-rental/account-statement.blade.php` | Fit the six-column combined statement and highlight subtotals on portrait A4. |
| `resources/js/modules/vehicle-rental/RentalReportsPage.tsx` | Describe both owner grouping choices in the report hub. |
| `resources/js/modules/vehicle-rental/rentalReportsApi.ts` | Type the grouping parameter. |
| `resources/js/modules/vehicle-rental/reports/OwnerDisbursementReportPage.tsx` | Offer grouping on both account pages. |
| `resources/js/modules/vehicle-rental/reports/AccountReportFilters.tsx` | Allow explicit selection of all agreements for the owner identified by an agreement when supplier lookup is unavailable. |
| `app/Modules/VehicleRental/Tests/OwnerStatementReportTest.php` | Check six vehicles, split payments, incomplete identities, currencies, scope, access, status, pagination and exports. |
| `app/Modules/VehicleRental/Tests/RentalReportsTest.php` | Verify the combined opening, separate credit, posting cutoff, workshop offset and settlement. |
| `resources/js/modules/vehicle-rental/RentalReportsPage.test.tsx` | Verify the renamed link and its access requirements. |
| `resources/js/modules/vehicle-rental/reports/RentalReports.test.tsx` | Exercise grouping, explicit expansion, status and export invalidation. |
| `docs/notes/2026-12-21-consolidated-owner-account-audit.md` | Record the audit, decisions and user guide. |
| `docs/changes/2026-12-21-consolidated-owner-accounts.md` | Record implementation and verification. |

## Verification and quality gates

The working tree started at `3e9113bed`. The project-wide PHP run overlapped implementation and discovered tests before the two new methods were added. Focused SQLite covered the final changes. The MySQL profile used a disposable MariaDB 10.4.32 database on loopback. The two database runs used OwnerStatementReportTest, RentalReportsTest, RentalMultiAgreementPaymentTest and CustomerAccountReportTest. SQLite also included ModuleMigrationBaselineTest and HistoricalRetentionMigrationTest.

| Check | Result |
| --- | --- |
| `php artisan test --no-ansi` | `1752 passed (18926 assertions)` in 632.76s. |
| `php vendor/bin/phpunit --do-not-cache-result --filter` with the six suites above | `OK (30 tests, 795 assertions)` in 33.176s. |
| `php vendor/bin/phpunit --do-not-cache-result -c phpunit.mysql.xml --filter` with the four rental suites | `OK (28 tests, 770 assertions)` in 110.354s. |
| `node node_modules/vitest/vitest.mjs run --pool=forks --maxWorkers=1 --reporter=verbose` | `Test Files  190 passed (190)` and `Tests  870 passed (870)` in 707.96s. Other suites emitted React timing and simulated API warnings. |
| `npm run typecheck` and `npm run lint` | Both exited 0 with no diagnostics. |
| `php vendor/bin/pint --test` | `{"tool":"pint","result":"passed"}` across the repository and again on the seven changed PHP files. |
| `npm run build` with two Rayon threads | `826 modules transformed.` and `built in 6.72s`. |
| `composer validate --strict` and `composer check-platform-reqs` | Composer reported a valid project and successful platform checks. |
| Python unittest discovery under `docs/audits` and `tests/bootstrap` | 19 financial audit tests and 7 MySQL bootstrap tests passed. |
| `git diff --check` | Exit 0. |
| `markdownlint-cli2 --no-globs` on both new records | `Summary: 0 issues in 0 files`. The first run included the configured repository glob and returned `3749 issues in 283 files` outside these records. |

An intermediate SQLite run passed 29 tests. The new incomplete-identity test then reproduced zero reconciliation accounts where four were required. The final runs include the correction. Pint formatted the extracted itemized statement method.

An isolated headless Chrome run used the production build and a disposable SQLite fixture. It followed both report links, changed grouping and status, selected an owner through agreement lookup, included all agreements, downloaded the combined PDF and narrowed back to one agreement. A changed scope disabled download. The selected share was 100,667.00. At a 390-pixel viewport the page measured 390 pixels. Poppler rendering confirmed a single portrait page for the sample owner and a landscape staff review. The renderer warned about Symbol and ArialUnicode font availability for the staff PDF. The displayed sample amounts and labels were legible.

Test servers were shut down and temporary databases removed. Verification did not include production records, a physical printer, deployment rehearsal, all tests on MariaDB or sustained load testing.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
