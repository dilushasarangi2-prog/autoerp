# Vehicle Rental owner statements and staff balance review

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objectives

The supplied vehicle account showed rental charges, overtime, a small additional charge, settlement and repair deduction together. The existing disbursements page separated those details and could include multiple owners. The [audit](../notes/2026-12-21-audit.md) covers the project inventory, sample arithmetic, research, alternatives and outstanding findings.

Two links in the rental report hub now reuse the existing scoped statement computation and disbursement endpoints. **Owner Balance Review** shows staff the closing position by owner, vehicle and currency. **Owner Statement by Vehicle** gives authorized staff a printable copy for one recipient. Both use the workspace calendar, stored invoice evidence and allocation dates. A credit or discount already reflected in a net document cannot reduce the balance a second time.

## Access and behavior

- Both paths require rental report access. The owner copy also requires owner agreement view access and a positive supplier identifier. A staff member can select the supplier from an agreement even without a separate supplier lookup. Owner records remain suppliers. This change creates no login or automated communication.
- Use the period, owner, agreement and vehicle filters as available. The staff view also filters by Payable, Net credit, Settled or Needs reconciliation. Currency totals use the entire filtered result. Incomplete balances are counted separately.
- Account screens show 50 review rows or one owner vehicle and currency at a time. Exports use all approved filters and omit the page. The 5,000-row guard rejects oversized results instead of silently shortening a statement.
- The recipient view keeps line amounts, units, rates, adjustments and document movements distinct. It leaves out the payment instrument, private review descriptions, and raw record identifiers. Before sharing, check the selected scope and the recorded text on each bill.

## Modified and created files

| File | Responsibility |
| --- | --- |
| `app/Modules/VehicleRental/Enums/OwnerBalanceStatus.php` | Define the four closing classifications used by the status filter. |
| `app/Modules/VehicleRental/Enums/OwnerReportType.php` | Register review and owner copy as statement variants. |
| `app/Modules/VehicleRental/Http/Controllers/RentalReportsController.php` | Pass validated filters to screen and export, choose the print template and orientation. |
| `app/Modules/VehicleRental/Http/Requests/OwnerDisbursementReportRequest.php` | Validate a required recipient, supported status values and page numbers. |
| `app/Modules/VehicleRental/Services/OwnerDisbursementReportService.php` | Forward export mode to the statement calculation. |
| `app/Modules/VehicleRental/Services/OwnerAccountStatementService.php` | Check owner access, collect the recipient's timeline, filter closing balances and calculate currency totals before paging. |
| `app/Modules/VehicleRental/Services/RentalFinancialReportTables.php` | Build the staff tables and the restricted recipient output shared by the UI and print paths. |
| `app/Modules/VehicleRental/Services/RentalReportDocuments.php` | Read stored rental units and support grouped decimal formatting. |
| `app/Modules/VehicleRental/Tests/OwnerStatementReportTest.php` | Exercise the sample figures, scope, currency separation, status, pagination, privacy, missing evidence and PDF output. |
| `app/Modules/VehicleRental/Tests/RentalMultiAgreementPaymentTest.php` | Verify both views after posting a multi-agreement disbursement. |
| `resources/views/reports/vehicle-rental/owner-copy.blade.php` | Render a portrait statement with separate sections per vehicle and currency. |
| `resources/js/app/router.tsx` | Register guarded routes for both screens. |
| `resources/js/modules/vehicle-rental/RentalReportsPage.tsx` | Provide audience-specific links. |
| `resources/js/modules/vehicle-rental/RentalReportsPage.test.tsx` | Verify links and permission-based visibility. |
| `resources/js/modules/vehicle-rental/agreementApi.ts` | Carry the selected agreement's party into report filters. |
| `resources/js/modules/vehicle-rental/rentalReportsApi.ts` | Type both report variants and closing statuses. |
| `resources/js/modules/vehicle-rental/reports/FinancialReportPage.tsx` | Support reports with required inputs before generation. |
| `resources/js/modules/vehicle-rental/reports/OwnerDisbursementReportPage.tsx` | Reuse the existing ledger controls with role-appropriate filters and generation rules. |
| `resources/js/modules/vehicle-rental/reports/RentalReports.test.tsx` | Verify selection, generation, stale filters and exported scope. |
| `resources/js/modules/vehicle-rental/reports/useRentalReport.ts` | Defer initial loading until the recipient is selected. |
| `docs/notes/2026-12-21-audit.md` | Record findings, scope and evidence for all modules. |
| `docs/changes/2026-12-21-vehicle-rental-owner-reports.md` | Preserve this verification record. |

## Verification

The initial project-wide run started at `e55f6a060` and overlapped development. It returned 1,747 passing PHP tests and 18,713 assertions. The first Vitest run completed 186 files before reporting four worker errors. Running those four files with both report tests passed 18 tests across six files. A partial mock initially omitted the customer lookup, which the tests caught and the updated mock preserves. Concurrent checks exhausted available memory during an intermediate build, lint and test run. The checks below used staggered runs. Pint corrected indentation in two changed PHP services. Temporary demonstration fixtures were removed before the final style check. An intermediate Vehicle Rental run reported `OK (428 tests, 5044 assertions)`. The final focused database runs include the assertions added during the full run.

The frontend suite reported React test timing and simulated browser warnings, including one in the new agreement selection test. The test now waits for asynchronous lookup updates. A focused rerun of both report suites after this test-only change returned `Test Files  2 passed (2)` and `Tests  13 passed (13)` without warnings. TypeScript and the changed test's ESLint check also passed again. Other suites' warnings remain.

| Check | Result |
| --- | --- |
| `php artisan test --no-ansi` | `1750 passed (18804 assertions)` in 520.52s. |
| SQLite with `php vendor/bin/phpunit --filter 'OwnerStatementReportTest\|RentalReportsTest\|RentalMultiAgreementPaymentTest\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest'` | `OK (26 tests, 588 assertions)`. |
| Disposable MariaDB 10.4.32 with `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'OwnerStatementReportTest\|RentalReportsTest\|RentalMultiAgreementPaymentTest'` | `OK (24 tests, 563 assertions)`. |
| `php vendor/bin/pint --test` | `{"tool":"pint","result":"passed"}`. |
| `npm run typecheck` | Exit 0 with no TypeScript errors. |
| `node node_modules/eslint/bin/eslint.js resources/js` | Exit 0 with no diagnostics. |
| `npm run build` with two Rayon threads | 824 modules transformed, built in 4.38 seconds. |
| `node node_modules/vitest/vitest.mjs run --pool=forks --maxWorkers=1 --reporter=verbose` | `Test Files  190 passed (190)` and `Tests  868 passed (868)` in 632.33s. |
| `git diff --check` | Passed, no whitespace errors. |
| Markdown lint on the two new records | `Summary: 0 issues in 0 files`. |

A local headless Chrome session used the production build with a disposable SQLite workspace. It authenticated, followed both hub links, filtered staff results to settled balances, selected an agreement, generated the owner copy and observed the PDF download. A second workspace enabled the supplier and vehicle lookups. The browser exercised both selectors, navigated to the second currency, checked both currencies in print preview and measured a document width of 390 pixels at a 390-pixel viewport. The server-side PDF test generated two A4 account sections. Poppler rendering confirmed that the sample totals and the carried credit in a different currency appeared on separate pages.

The browser session used test data. No production database, owner accounts or external delivery were involved. The live MariaDB run covered the selected rental suites. Physical printing, real customer data and deployment readiness remain outside this verification.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
