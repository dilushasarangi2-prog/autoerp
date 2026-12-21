# Customer rental balances and statements

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objectives

Customer billing and aging reports show charges and open invoices. A period statement also needs to explain the opening balance, receipts against earlier invoices, credits, reversals and closing balance. The two new reports are available under **Vehicle Rental → Reports → Commercial Revenue & Receivables**. They share the owner reports' statement calculation, scoped rental document reader and export controls. They do not change posted documents, payments, permissions or schema.

| Report | Audience and filters |
| --- | --- |
| Customer Balance Review | Staff with rental report access can choose a period, customer, agreement and closing status. Receivable, Net credit, Settled and Needs reconciliation are separate choices. Currency totals cover the full filtered set, with 50 accounts shown per page. |
| Customer Statement by Agreement | Staff with additional customer agreement view access select a customer or a customer agreement. One recipient is mandatory for the screen, print, HTML and PDF. Each page of results shows one agreement and currency. Exports include all matching accounts. |

The customer lookup requires the Customers module and customer view permission. Staff without that lookup can select an agreement to identify its customer. Selecting a new customer clears the old agreement. The workspace calendar sets the default period from the first day of the current month to today. Generate the report after editing filters to re-enable export.

## Accounting and sharing

- A single invoice can span multiple vehicles during replacement or handover. Each charge belongs to one customer, agreement and currency. The statement includes the registration when the existing rental document resolver identifies one vehicle. An unresolved agreement remains in a separate group and is excluded by a specific agreement filter.
- Posted outbound rental documents use posting dates when available. Credit notes reduce the balance. Recorded lines and adjustments explain the signed invoice amount without changing it again. Receipt allocations and reversals use their own business dates. Only the applied share of a receipt appears on each agreement.
- This is a rental document statement. Unapplied advances, deposits held and other lines of business are outside the calculation. Use the existing aging analysis for individual outstanding invoices and the deposit report for security deposits.
- Known balances and credits are separate by currency. Incomplete reversal evidence leaves affected amounts pending and excludes them from the corresponding totals. Exports reject over 5,000 review accounts or 5,000 statement rows. Review recorded invoice wording before sharing. Private review descriptions and payment instruments are omitted.
- Customer access follows the existing staff-prepared recipient workflow. This change creates no external sign-in or automatic delivery.

## Modified and created files

| File | Responsibility |
| --- | --- |
| `app/Modules/VehicleRental/Enums/CustomerReportType.php` | Define the two supported customer views. |
| `app/Modules/VehicleRental/Enums/OwnerBalanceStatus.php` → `app/Modules/VehicleRental/Enums/RentalBalanceStatus.php` | Share balance classifications and distinguish receivables from payables. |
| `app/Modules/VehicleRental/Http/Requests/CustomerAccountReportRequest.php` | Validate the period, customer, agreement, status, report type and page. |
| `app/Modules/VehicleRental/Http/Requests/OwnerDisbursementReportRequest.php` | Preserve the owner status choices. |
| `app/Modules/VehicleRental/Routes/api.php` | Register the customer report and export under existing report middleware. |
| `app/Modules/VehicleRental/Http/Controllers/RentalReportsController.php` | Serve customer JSON and formatted outputs and select the common print layout. |
| `app/Modules/VehicleRental/Services/OwnerAccountStatementService.php` → `app/Modules/VehicleRental/Services/RentalAccountStatementService.php` | Share the scoped balance calculation, restrict recipients and group customer movements by agreement. |
| `app/Modules/VehicleRental/Services/OwnerDisbursementReportService.php` | Delegate owner statement authorization and calculation to the shared service. |
| `app/Modules/VehicleRental/Services/RentalFinancialReportTables.php` | Present review totals, document detail, due dates and balances for the correct audience. |
| `resources/views/reports/vehicle-rental/owner-copy.blade.php` → `resources/views/reports/vehicle-rental/account-statement.blade.php` | Reuse the portrait account layout. |
| `app/Modules/VehicleRental/Tests/CustomerAccountReportTest.php` | Verify account math, visibility, mixed currencies, missing dates, scope, filters, reversals and exports. |
| `app/Modules/VehicleRental/Tests/RentalMultiAgreementPaymentTest.php` | Verify real posting and split allocations at a historical cutoff. |
| `resources/js/app/router.tsx` | Guard both report pages. |
| `resources/js/modules/vehicle-rental/RentalReportsPage.tsx` | List the reports with audience and permission information. |
| `resources/js/modules/vehicle-rental/agreementApi.ts` | Return the party with each agreement selection. |
| `resources/js/modules/vehicle-rental/rentalReportsApi.ts` | Type customer report requests, results and the shared statuses. |
| `resources/js/modules/vehicle-rental/reports/AccountReportFilters.tsx` | Keep party and agreement selection consistent and show the applicable status options. |
| `resources/js/modules/vehicle-rental/reports/CustomerAccountReportPage.tsx` | Configure the staff review and single-recipient statement. |
| `resources/js/modules/vehicle-rental/reports/OwnerDisbursementReportPage.tsx` | Reuse the common filters while retaining owner vehicle selection and ledger tabs. |
| `resources/js/modules/vehicle-rental/RentalReportsPage.test.tsx` | Check hub visibility and destination links. |
| `resources/js/modules/vehicle-rental/reports/RentalReports.test.tsx` | Test required selection, scope, period, status, paging and stale export protection. |
| `resources/js/modules/vehicle-rental/RentalExpensesPage.test.tsx` | Include the party in the agreement fixture. |
| `resources/js/modules/vehicle-rental/RentalRunningChartReportPage.test.tsx` | Include the party in the agreement fixture. |
| `docs/notes/2026-12-21-audit.md` | Update the link to the renamed statement service. |
| `docs/changes/2026-12-21-vehicle-rental-customer-reports.md` | Record usage, decisions and verification. |

## Verification and quality gates

The starting revision was `8223f3bd3`. The first multi-agreement test sent an HTTP request inside a tenant execution callback. Moving it outside the callback preserved the tenant boundary. An escaped JSON slash in the assertion was resolved by asserting the decoded field. Pint fixed import order and formatting in three files.

| Check | Result |
| --- | --- |
| `php artisan test --no-ansi` | `1752 passed (18913 assertions)` in 474.77s. |
| `php vendor/bin/phpunit --filter 'CustomerAccountReportTest\|RentalMultiAgreementPaymentTest\|OwnerStatementReportTest\|RentalReportsTest\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest'` | SQLite reported `OK (28 tests, 698 assertions)`. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'CustomerAccountReportTest\|RentalMultiAgreementPaymentTest\|OwnerStatementReportTest\|RentalReportsTest'` | Disposable MariaDB 10.4.32 reported `OK (26 tests, 673 assertions)`. |
| `php vendor/bin/pint --test` | `{"tool":"pint","result":"passed"}` |
| Focused Vitest run for RentalReports and RentalReportsPage with one fork | `Test Files  2 passed (2)` and `Tests  15 passed (15)` |
| `node node_modules/vitest/vitest.mjs run --pool=forks --maxWorkers=1 --reporter=verbose` | `Test Files  190 passed (190)` and `Tests  870 passed (870)` in 619.81s. |
| `npm run typecheck` and `npm run lint` | Both exited 0 with no diagnostics. |
| `npm run build` with two Rayon threads | `826 modules transformed.` and `built in 4.32s` |
| `git diff --check` | Exit 0, no whitespace errors. |
| Markdown lint for the change record and updated audit | `Summary: 0 issues in 0 files` |

The full PHP run began before the last customer wording and reversal checks. The focused SQLite and MariaDB runs covered the final version. Existing React test timing warnings occurred in unrelated frontend suites.

A headless Chrome test used the production build and signed in to a disposable local SQLite workspace. It navigated both hub links, selected the customer, dates and receivable status, generated the agreement statement, checked both currencies through pagination and print preview, downloaded the PDF and confirmed that an edited filter disabled export. At a 390-pixel viewport the document width was 390 pixels. The initial browser test selector also matched an organization option, so it was scoped to the visible lookup list.

Poppler rendering confirmed that the landscape staff review and both portrait customer pages were legible. Sample data reconciled 1,000.00 brought forward plus a net 240.00 invoice less 40.00 credit and a 700.00 receipt to 500.00 outstanding. A second currency kept its separate 10.123 credit. The local test server and disposable databases were shut down and removed. Production data, physical printing and full-suite MariaDB coverage were outside this check.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
