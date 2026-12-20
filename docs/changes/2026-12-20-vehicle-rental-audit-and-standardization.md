# Vehicle Rental End-to-End Audit, Optional Running Charts & Consolidated Billing Standardization

- **Date**: 2026-12-20
- **Author**: Kasun Vimarshana <kasunvmail@gmail.com>
- **Scope**: `VehicleRental` backend & frontend billing workflows, `PromotionRuntimeService`, end-to-end PHPUnit & Vitest verification

## Summary of Audit Fixes & Enhancements

### High Priority
- **H1 — Running Charts Optional & Auto-Detected in Customer Billing (`BillingCycleRequest`, `TwoStageInvoicingService`, `BillingCycleWizardModal.tsx`)**:
  - Added `'auto'` mode support in `BillingCycleRequest` and `TwoStageInvoicingService::createCycle()` to automatically detect and attach unblocked finalized Running Charts when present, or fall back cleanly to `without_running_chart`.
  - Fixed `TwoStageInvoicingService::attachRunningCharts()` so passing an empty `$chartIds = []` updates `billing_mode` to `BillingCycleMode::WithoutRunningChart` and transitions `status` back to `Draft` (or `Stage1Generated` if a provisional invoice exists) while resyncing `Agreed Driver Rate` cleanly.
  - Fixed `TwoStageInvoicingService::previewFinalStage()` `unattached_chart_count` to count only unblocked unattached candidate charts.
  - Updated `BillingCycleWizardModal.tsx` to default `billingMode` to `'without_running_chart'`, unconditionally proceed to Step 2 auto-detection when `startWithCompleteInvoice` is enabled, treat 0-chart and all-blocked-chart cycles as non-blocking informational states, auto-detect/attach eligible unblocked charts when jumping directly from Step 1 to Step 3 or Step 4 on both `draft` and `stage1_generated` cycles via `loadFinalPreview()`, and refresh Step 3 preview after adding/removing manual items or queued adjustments.
- **H2 — `HrEmployee` Name Resolution (`AgreementAdjustmentResource`, `RentalExpenseResource`)**:
  - Replaced invalid `$employee->name` property access with `$employee->display_name` plus structured fallback (`first_name`, `middle_name`, `last_name`, then `'Driver'`/`'Employee'`).
- **H3 — Wizard Hydration on Existing Cycle Reopen (`BillingCycleWizardModal.tsx`)**:
  - Added `getBillingCycle(initialCycle.id)` hydration on modal open so `charts`, `items`, `finalization_mode`, and `notes` hydrate cleanly even when launched from summary lists.

### Medium Priority
- **M1 — Forward Cycle & Finalize Notes (`BillingCycleController`, `TwoStageInvoicingService`, `BillingCycleWizardModal.tsx`)**:
  - Forwarded `$cycle->notes` onto provisional Stage-1 invoices and forwarded both `$cycle->notes` and optional finalize `notes` onto final Customer invoices (and included `notes` in `BillingCycleController::preview()`, `documentPreview()`, and `documentPreviewToken()`).
- **M2 — Civil Workspace Timezone Defaults (`AgreementAdjustmentController`, `RentalExpenseService`)**:
  - Replaced UTC/server `toDateString()`/`now()->toDateString()` calls with `RentalCalendar::civilDate()` and `RentalCalendar::today($context)`.
- **M3 — Agreement-Start Anniversary Monthly Proration (`RentalDriverPricing`)**:
  - Aligned `RentalDriverPricing::forPeriod()` with `BaseRentPreview` using `$agreement->starts_on` anniversary-month cumulative quantization.
- **M4 — Unified Customer & Owner 4-Step Consolidated Wizards (`TwoStageInvoicingService`, `OwnerSettlementBillingService`, `RentalBillingWizardShell.tsx`, `BillingCycleWizardModal.tsx`, `OwnerSettlementModal.tsx`)**:
  - Returned `paired_agreements` from overlapping non-cancelled `VehicleUse` records (respecting `returned_at` precedence over planned `ends_at`) in both `previewFinalStage()` and `previewOwnerSettlementBill()`, plus `expense_allocations` in Customer `previewFinalStage()` and `notes` in `OwnerSettlementBillingService` `document_preview`.
  - Enabled `Both Customer & Owner` adjustment creation in Step 3 (`WizardQueuedAdjustmentsSection`) even when zero Running Charts exist, with a validated paired-agreement selector when multiple paired agreements overlap the period.
  - Added Confirmed Customer Expense Recoveries table to Customer Step 3, removed the conflicting legacy `chargeTarget` (`adjustment_target`) form in Customer Step 3, auto-cancelled newly created unfinalized empty draft cycles on wizard close/cancel while preserving existing persisted drafts, added `Bill Notes (Optional)` to Owner Step 4 + `RentalCycleDocumentPreview` notes rendering, and prevented `OwnerSettlementModal` from advancing steps if `fetchPreview()` fails.
- **M5 — Statement `driver_amount` Deduction Filtering (`TwoStageInvoicingService::getCycleStatementData()`)**:
  - Filtered `$driverAmount` strictly to `BillingCycleItemType::Addition` so `DriverAllowance` credit deductions do not inflate `driver_amount` or corrupt `net_additions`.
- **M6 — Safe Billing Period Clamping in Preview Modals (`RentalQuotationPreviewModal.tsx`, `RentalOwnerBillPreviewModal.tsx`)**:
  - Loaded agreement bounds via `getAgreement` (when available) and clamped initial dates via `computeSafeBillingPeriod()`.
- **M7 — Pass-Through Receipt Tax Clarity & `PromotionRuntimeService` Guards (`RecordTripFinancialModal.tsx`, `RentalExpenseEditor.tsx`, `RentalExpensesPage.tsx`, `PromotionRuntimeService.php`)**:
  - Clarified UI copy that `CustomerRecovery` bills `Net + Markup` under the customer's Tax Module rules (receipt input tax is not automatically added to 0%-tax customer invoices).
  - Eliminated N+1 queries in `PromotionRuntimeService::available()` using batched lookups and added missing `tenant_id` and `items.deleted_at IS NULL` guards across card template, offer (including `unassignedOffers` `reward_item_id`), and item joins.

### Low Priority
- **L1 — `ADJ-` Prefix Search**: Parsed `ADJ-` numeric IDs in `AgreementAdjustmentController::index()`.
- **L2 — Accessible Inline Void Form**: Replaced `window.prompt()` in `TripAdjustmentsAndExpensesPanel.tsx` with an inline validated void reason form.
- **L3 — Preview Validation & Multi-Vehicle Quotation Labels**: Added `after_or_equal` date rules on `owner-bill-preview` in `RentalBillingDocumentRequest.php` and attributed all overlapping custody vehicles in `RentalBillingDocumentService::previewQuotation()`.
- **L4 — Vitest `act(...)` Cleanup**: Eliminated initial-mount/no-op reset microtasks in `GenericLookupSelect.tsx`, memoized lookup search callbacks in `RentalExpenseEditor.tsx`, and awaited settled UI/lookup states in `BillingCycleWizardModal.test.tsx`, `VehicleUseEditor.test.tsx`, `RentalReports.test.tsx`, `RentalExpenseEditor.test.tsx`, `VehicleFinanceEditor.test.tsx`, `OwnerSettlementModal.test.tsx`, and `TripAdjustmentsAndExpensesPanel.test.tsx` (yielding 0 `act(...)` warnings across all 40 VehicleRental Vitest specs).

## Files Changed
- `app/Modules/VehicleRental/Http/Requests/BillingCycleRequest.php`
- `app/Modules/VehicleRental/Http/Controllers/BillingCycleController.php`
- `app/Modules/VehicleRental/Http/Controllers/AgreementAdjustmentController.php`
- `app/Modules/VehicleRental/Http/Resources/AgreementAdjustmentResource.php`
- `app/Modules/VehicleRental/Http/Resources/RentalExpenseResource.php`
- `app/Modules/VehicleRental/Http/Requests/RentalBillingDocumentRequest.php`
- `app/Modules/VehicleRental/Services/TwoStageInvoicingService.php`
- `app/Modules/VehicleRental/Services/OwnerSettlementBillingService.php`
- `app/Modules/VehicleRental/Services/RentalBillingDocumentService.php`
- `app/Modules/VehicleRental/Services/RentalDriverPricing.php`
- `app/Modules/VehicleRental/Services/RentalExpenseService.php`
- `app/Modules/Promotion/Services/PromotionRuntimeService.php`
- `app/Modules/VehicleRental/Tests/AuditAndStandardizationTest.php`
- `app/Modules/VehicleService/Tests/VehicleServiceEngineTest.php`
- `resources/js/modules/vehicle-rental/agreementApi.ts`
- `resources/js/modules/vehicle-rental/rentalBillingApi.ts`
- `resources/js/modules/vehicle-rental/RentalBillingWizardShell.tsx`
- `resources/js/modules/vehicle-rental/BillingCycleWizardModal.tsx`
- `resources/js/modules/vehicle-rental/OwnerSettlementModal.tsx`
- `resources/js/modules/vehicle-rental/RentalQuotationPreviewModal.tsx`
- `resources/js/modules/vehicle-rental/RentalOwnerBillPreviewModal.tsx`
- `resources/js/modules/vehicle-rental/RecordTripFinancialModal.tsx`
- `resources/js/modules/vehicle-rental/RentalExpenseEditor.tsx`
- `resources/js/modules/vehicle-rental/RentalExpensesPage.tsx`
- `resources/js/modules/vehicle-rental/TripAdjustmentsAndExpensesPanel.tsx`
- `resources/js/shared/components/GenericLookupSelect.tsx`
- `resources/js/modules/vehicle-rental/RentalCycleDocumentPreview.tsx`
- `resources/js/modules/vehicle-rental/BillingCycleWizardModal.test.tsx`
- `resources/js/modules/vehicle-rental/OwnerSettlementModal.test.tsx`
- `resources/js/modules/vehicle-rental/RentalQuotationPreviewModal.test.tsx`
- `resources/js/modules/vehicle-rental/RentalOwnerBillPreviewModal.test.tsx`
- `resources/js/modules/vehicle-rental/TripAdjustmentsAndExpensesPanel.test.tsx`
- `resources/js/modules/vehicle-rental/RentalExpenseEditor.test.tsx`
- `resources/js/modules/vehicle-rental/VehicleFinanceEditor.test.tsx`
- `resources/js/modules/vehicle-rental/VehicleUseEditor.test.tsx`
- `resources/js/modules/vehicle-rental/reports/RentalReports.test.tsx`

## Verification Results (Post-Final-Edit)
- `php artisan test`: **1747 passed** (18,712 assertions), 0 failures (SQLite in-memory; includes `AuditAndStandardizationTest`, `VehicleRental`, `VehicleServiceEngineTest`, `TenantIsolationArchitectureTest`, `CoreModuleArchitectureTest`, `HistoricalRetentionMigrationTest`).
- `php vendor/bin/phpunit -c phpunit.mysql.xml app/Modules/VehicleRental/Tests/AuditAndStandardizationTest.php app/Modules/VehicleRental/Tests/RunningChartAdjustmentsConsolidationTest.php app/Modules/VehicleRental/Tests/TwoStageInvoicingTest.php app/Modules/VehicleService/Tests/VehicleServiceEngineTest.php`: **OK (127 tests, 987 assertions)** on disposable MySQL `autoerp_test`.
- `php vendor/bin/pint --test`: **passed** (0 style issues).
- `npm run typecheck`: **passed** (`tsc --noEmit` exit code 0).
- `npm run lint`: **passed** (`eslint resources/js` exit code 0).
- `npm run build`: **passed** (`vite build` exit code 0, built in 2.34s).
- `npx vitest run --pool=forks --maxWorkers=1`: **190 test files passed, 866 tests passed**, 0 failures (0 `act(...)` warnings across all 40 VehicleRental test files).
