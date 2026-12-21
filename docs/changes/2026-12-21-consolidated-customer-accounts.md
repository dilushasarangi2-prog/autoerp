# Consolidated customer accounts for Vehicle Rental

## Context and objectives

A customer can hold several agreements and pay invoices from more than one agreement with one receipt. Staff need to see the customer's total, follow up on balances with no new activity and prepare a statement for that customer. The two existing reports now support those tasks under **Vehicle Rental → Reports → Commercial Revenue & Receivables**.

- **Customer Balance Review** shows staff the amounts due, credits and accounts needing reconciliation. Set **Closing status** to **Receivable** and select **Only carried balances with no period activity** to find outstanding accounts that did not move during the selected period.
- **Customer Statement of Accounts** requires one customer and customer agreement view access. Select a customer or identify them through a rental agreement. If customer lookup is unavailable, explicitly select **Include all agreements** to expand beyond the chosen agreement. Print preview and PDF include all matching pages.
- Both reports default to **Agreement (separate balances)** for itemized review. Choose **Customer (combined agreements)** to combine the selected agreements by customer and currency. Changing the grouping preserves an existing agreement filter. Generate the report again after changing filters to enable export.

The API accepts `group_by=agreement` or `group_by=customer`. Only `balance_review` accepts `carried_only=1`. The service applies customer, agreement and date limits before computing the closing status and activity of each group. It applies the staff filters before calculating totals and paginating. A credit on one agreement can offset a receivable on another in the combined view. This changes presentation only. It makes no transfer between agreements.

Opening plus signed posted invoices, debits, credits, document reversals and applied receipts determines closing. The invoice total already includes its discounts and tax. Receipt allocations on the same day for the same payment appear together within the selected scope. Later allocations and reversals keep their own dates. Unapplied amounts and deposits stay out of the balance. Missing customer or currency identifiers keep affected documents separate and pending reconciliation in the combined review.

The existing reporting permissions, tenant and organization scope, routes and posting rules remain in force. Staff prepare the customer copy. There is no new customer login, automatic delivery, persistence change or migration.

## Modified and created files

| File | Responsibility |
| --- | --- |
| `app/Modules/VehicleRental/Enums/CustomerAccountGrouping.php` | Define the two customer grouping choices. |
| `app/Modules/VehicleRental/Http/Requests/CustomerAccountReportRequest.php` | Validate grouping and restrict the carried balance filter to staff review. |
| `app/Modules/VehicleRental/Services/RentalAccountStatementService.php` | Combine customer balances and receipt allocations, preserve selected shares and filter inactive balances. |
| `app/Modules/VehicleRental/Services/RentalFinancialReportTables.php` | Build staff totals and statement sections with agreement references, due dates and signed movements. |
| `resources/views/reports/vehicle-rental/account-statement.blade.php` | Use the shared layout selection for both customer and owner statements. |
| `resources/js/modules/vehicle-rental/RentalReportsPage.tsx` | Describe both customer reports and available grouping choices. |
| `resources/js/modules/vehicle-rental/rentalReportsApi.ts` | Type customer grouping and the carried balance parameter. |
| `resources/js/modules/vehicle-rental/reports/CustomerAccountReportPage.tsx` | Expose grouping, scope and the staff activity filter. |
| `resources/js/modules/vehicle-rental/reports/AccountReportFilters.tsx` | Allow explicit expansion from a selected agreement to its customer or owner. |
| `resources/js/modules/vehicle-rental/reports/OwnerDisbursementReportPage.tsx` | Adopt the shared agreement selection property. |
| `app/Modules/VehicleRental/Tests/CustomerAccountReportTest.php` | Exercise filters, currency precision, reversals, privacy, authorization and exports. |
| `app/Modules/VehicleRental/Tests/RentalMultiAgreementPaymentTest.php` | Verify selected shares and cutoffs for a receipt allocated on two dates. |
| `resources/js/modules/vehicle-rental/RentalReportsPage.test.tsx` | Check customer report visibility and naming. |
| `resources/js/modules/vehicle-rental/reports/RentalReports.test.tsx` | Check scope selection, filtering and export invalidation. |
| `docs/changes/2026-12-21-consolidated-customer-accounts.md` | Record the decisions, usage and verification. |

## Verification and quality gates

The working tree started at `cf680c976`. The focused database runs included CustomerAccountReportTest, RentalMultiAgreementPaymentTest, OwnerStatementReportTest and RentalReportsTest. SQLite also included ModuleMigrationBaselineTest and HistoricalRetentionMigrationTest. The MySQL profile used a disposable MariaDB 10.4.32 database.

| Check | Result |
| --- | --- |
| `php artisan test --no-ansi` | 1,755 tests and 19,146 assertions passed in 424.61s. |
| `php vendor/bin/phpunit --do-not-cache-result --filter` with the six suites | 31 tests and 917 assertions passed in 26.470s. |
| `php vendor/bin/phpunit --do-not-cache-result -c phpunit.mysql.xml --filter` with the four rental suites | 29 tests and 892 assertions passed in 85.236s. |
| `node node_modules/vitest/vitest.mjs run --pool=forks --maxWorkers=1 --reporter=verbose` | 862 tests passed in 189 files. One worker failed to start. The focused rerun passed all 23 tests in three files, including the eight missing tests. Combined coverage was 870 tests in 190 files. |
| `npm run typecheck` and `npm run lint` | Both exited 0 with no diagnostics. |
| `npm run build` with one Rayon thread and two libuv threads | 826 modules transformed in 9.57s. |
| `php vendor/bin/pint --test` | Passed across the repository after removing the temporary browser fixture flagged in the first run. |
| `composer validate --strict` and `composer check-platform-reqs` | Project valid and platform requirements satisfied. |
| `python -m unittest discover` with `-s docs/audits` and `-s tests/bootstrap` | 19 financial audit tests and 7 MySQL bootstrap tests passed. |
| `git diff --check` and `markdownlint-cli2 --no-globs` on this record | No whitespace or Markdown issues. |

Concurrent verification initially exhausted the Windows virtual memory limit during the build, PHP suite and one Vitest worker startup. The build and PHP suite passed on separate runs. Comparing the Vitest log with the tracked test files identified the missing VehicleServiceLineEditor.test.tsx. The rerun included that file, RentalReportsPage.test.tsx and RentalReports.test.tsx. Other suites logged React timing and simulated API warnings.

Headless Chrome followed both links against a disposable SQLite fixture using the production build. The three agreements opened at LKR 60,000.00. Invoices of 230,000.00, a credit of 8,500.00 and applied receipts of 165,000.00 yielded 116,500.00 outstanding. The carried balance filter isolated CA-310 at 20,000.00. Narrowing the statement to CA-120 included only 110,000.00 of the receipt and closed at 65,000.00. Editing filters disabled download until regeneration. The page fit a 390-pixel viewport.

The browser downloaded the statement. Poppler rendered a single portrait page for the statement and a single landscape page for the staff review. It warned about Symbol and ArialUnicode fonts on the staff PDF. The sample amounts and labels were legible. Test servers were stopped and temporary databases removed. Verification excluded production data, physical printing, sustained load and the full suite on MariaDB.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
