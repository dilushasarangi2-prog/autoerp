# 2026-12-19 Review Fixes, Queued Adjustment Enum Alignment & Regression Coverage

- **Author**: Kasun Vimarshana (<kasunvmail@gmail.com>)
- **Phone**: +94713525253
- **Scope**: Adversarial review fixes for queued adjustment status/category enum mismatches, quotation period preservation, standalone statement fallback hydration, and additional PHPUnit/Vitest regression tests.

## Context & Objectives
During end-to-end review of the billing consolidation changes:
1. `AgreementFinancialSummaryPanel.tsx` and `BillingCycleWizardModal.tsx` used invalid `'pending'` status and invalid category strings (`'downtime_rebate'`, etc.) against `/api/v1/vehicle-rental/adjustments`, which strictly enforces `AgreementAdjustmentStatus` (`draft`, `authorized`, `applied`, `voided`) and `AgreementAdjustmentCategory` (`commercial_rebate`, `downtime_compensation`, `damage_chargeback`, `traffic_fine`, `other`).
2. `RentalInvoiceCreateModal.tsx` overwrote `periodFrom` with `agreement.starts_on` upon loading agreement metadata even when `initialPeriodFrom` was provided from Quotation Preview.
3. `RentalBillingDocumentService::statementOperationalContext()` (`$cycle === null` fallback) dropped base rent attribution when multiple vehicles had running charts and left `vehicle_attributions` empty for single-vehicle base-rent documents without charts.
4. `BillingCycleWizardModal.tsx` lacked guidance when a chart-mode consolidated cycle had zero eligible finalized running charts in the selected period.

## Modified & Created Files Summary

| File | Change Description |
|---|---|
| [AgreementFinancialSummaryPanel.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/AgreementFinancialSummaryPanel.tsx) | Aligned queued adjustment category options and default (`downtime_compensation`) with `AgreementAdjustmentCategory`, enabled Void button for `authorized`/`draft` adjustments, and added consolidation guidance to the standalone note dialog. |
| [AgreementFinancialSummaryPanel.test.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/AgreementFinancialSummaryPanel.test.tsx) | Updated queued adjustment test fixture to use real `authorized` / `voided` statuses and `downtime_compensation` category. |
| [BillingCycleWizardModal.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/BillingCycleWizardModal.tsx) | Changed `listAgreementAdjustments` filter from invalid `'pending'` to `'authorized'` and added empty-chart guidance on the Charts tab. |
| [BillingCycleWizardModal.test.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/BillingCycleWizardModal.test.tsx) | Added Vitest coverage verifying `listAgreementAdjustments` queries `status: 'authorized'` and renders pending queued adjustments. |
| [RentalInvoiceCreateModal.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalInvoiceCreateModal.tsx) | Preserved `initialPeriodFrom` when `getAgreement` resolves and added `initialPeriodFrom` to effect dependencies. |
| [RentalBillingDocumentService.php](file:///d:/project-new/AutoERP/app/Modules/VehicleRental/Services/RentalBillingDocumentService.php) | Apportioned base rent across multi-vehicle charts and hydrated single-vehicle base-rent attribution in `statementOperationalContext()` when `$cycle === null`. |
| [RentalBillingDocumentTest.php](file:///d:/project-new/AutoERP/app/Modules/VehicleRental/Tests/RentalBillingDocumentTest.php) | Replaced raw `DB::table('vehicles')` helper with `Vehicle::query()->create(...)` and added `test_queued_adjustment_api_and_owner_settlement_statement_with_deferred_deduction`. |
| [PayrollApiTest.php](file:///d:/project-new/AutoERP/app/Modules/Payroll/Tests/PayrollApiTest.php) | Added HTTP 422 assertions when `expected_version` is omitted on `calculate`, `approve`, `pay`, and `reverse`. |
| [DetailedVehicleServiceReportTest.php](file:///d:/project-new/AutoERP/app/Modules/Reporting/Tests/DetailedVehicleServiceReportTest.php) | Added PHPUnit test verifying `DetailedVehicleServiceReportService` excludes `cancelled`, `void`, and `reversed` invoices from totals and status counts. |

## Verification & Quality Gate Results
- `php artisan test` (default `.env`, `APP_TIMEZONE=Asia/Colombo`, SQLite): **1,733 passed (18,509 assertions)**, 0 failed.
- `php artisan test --filter "ModuleMigrationBaselineTest|HistoricalRetentionMigrationTest"`: **2 passed (25 assertions)**.
- `php vendor/bin/pint --test`: **passed** (0 style violations).
- `npx eslint resources/js`: **passed** (0 errors, 0 warnings).
- `npx tsc --noEmit`: **passed** (0 errors).
- `npm run build`: **passed** (`vite build`, 820 modules, built in 3.33s).
- `npx vitest run --pool=forks --maxWorkers=1 resources/js/modules/vehicle-rental/`: **39/39 files, 212/212 tests passed**.
- Full Vitest run (`npx vitest run --pool=forks --maxWorkers=1`) ran prior to the final 4-file VehicleRental UI/test tweak: **189/189 files, 846/846 tests passed**.
- `phpunit.mysql.xml`: Not executed in this session (requires explicit `DB_CONNECTION=mysql` / `DB_DATABASE=*_test` / `DB_HOST` target credentials).
