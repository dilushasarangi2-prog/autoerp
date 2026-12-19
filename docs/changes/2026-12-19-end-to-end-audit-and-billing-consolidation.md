# 2026-12-19 End-to-End Audit Fixes & Vehicle Rental Consolidated Billing

- **Author**: Kasun Vimarshana (<kasunvmail@gmail.com>)
- **Scope**: System-wide bug/timezone/scoping fixes (Vehicle Rental, Finance, Reporting, Voucher, Inventory, Payroll, Purchase, Promotion, Invoice) and consolidation of Customer Invoices & Owner Bills into itemized single-document flows.

## Summary of Changes

### 1. Timezone & Persistence Foundations (C1, C2)
- Promoted `UtcImmutableDateTime` to `Modules\Core\Casts\UtcImmutableDateTime` (handling strings, `DateTimeInterface`, and numeric timestamps in UTC) and updated Auth token/session models to use it.
- Applied `UtcImmutableDateTime` to UTC-persisted operational datetime columns on `VehicleUse`, `RunningChart`, `BillingCycleChart`, `RentalReservation`, and `VehicleRentalReassignment`.
- Mocked `WORKSPACE_TIMEZONE => 'UTC'` in `OwnerSourceTest` and `UsageChargeBillingTest` where tests assert explicit `+00:00` UTC date-boundary literals while keeping `phpunit.xml` free of `APP_TIMEZONE=UTC`.
- Fixed `VehicleRentalInvoiceRestorationHandler::restore()` so cancelling a single-stage customer consolidated invoice (`initial_invoice_id === null && final_invoice_id === $context->invoiceId`) reopens the `BillingCycle` instead of permanently cancelling it.

### 2. Vehicle Rental Billing Accuracy & Consolidation (H1–H5, H10, M1–M3, M10–M11, L1–L2, L6)
- **H2**: Updated `RentalBillingDocumentService::cancelDocument()` to void sole-source `UsageChargeSource` records alongside `BaseChargeSource` (respecting `MileageAllowance::assertReversible()`).
- **H3**: Updated `VehicleDriverReassignmentService::replaceVehicle()` so open-ended owner agreements (`ends_on === null`) still receive unearned rent deductions bounded by active cycle/base coverage and workspace civil dates.
- **H4**: Fixed `RentalBillingDocumentService::getSummary()` and `formatDocumentItem()` owner gross billed calculations to reconcile `grand_total + withholding + deductions`.
- **H5**: Fixed `TwoStageInvoicingService::prepareFinalDocument()` to reject unbacked standalone `CreditNote` generation whenever `initial_invoice_id === null`, regardless of finalization mode.
- **H10**: Hydrated `vehicle_attributions`, `driver_attributions`, `charts`, and `reassignments` in `RentalBillingDocumentService::getStatementData()` from linked cycles/settlements.
- **M1–M3, M10, L1–L2, L6**:
  - Removed dead duplicate `TwoStageInvoicingService::previewCustomerQuotation()`.
  - Fixed `BillingCycleChart` & `BillingCycleItem` `booted()` guards to call `parent::booted()` and query `BillingCycle` existence without lazy-loading exceptions.
  - Replaced server `now()` fallback in `VehicleDriverReassignmentController::reassignUseDriver()` with `RentalCalendar::now()`.
  - Enforced `AgreementFields::DECIMAL_PATTERN` and prohibited `invoice_id` on `AgreementAdjustmentRequest`; removed silent `EXPENSE_MANAGE` gate and included `markup_amount` in `TwoStageInvoicingService::customerRecoveries()`.
  - Switched `AgreementController`, `BaseRentBillingController`, and `UsageChargeBillingController` to forward `$request->validated()`; fixed `AgreementRequest` so `createFinancialAdjustment` checks both `invoice_date` and `target_invoice_id` coherently.
  - Restricted `BillingCycleRequest` `billing_mode` via `Rule::enum(BillingCycleMode::class)`, fixed `RentalReportDocuments::component()` `rental_category` metadata mapping, computed `RentalBillingDocumentService::documentDeductions()` directly from line discounts and Decrease adjustments, and guarded `effect === Decrease`/`Increase` in `InvoiceCalculationService`.
- **Frontend Consolidation & M11**:
  - Wired queued `AgreementAdjustment` creation, listing, and voiding into `AgreementFinancialSummaryPanel.tsx` and displayed pending queued adjustments inside `BillingCycleWizardModal.tsx`.
  - Set `startWithCompleteInvoice` on new customer billing cycles in `AgreementFinancialSummaryPanel.tsx` and simplified `BillingCycleWizardModal.tsx` when `startWithCompleteInvoice` is enabled (tucking two-stage options under Advanced Strategy).
  - Added a one-click `Defer Excess Deductions to Future Bill` workflow in `OwnerSettlementModal.tsx` so overflowing confirmed deductions can be deferred cleanly instead of deadlocking owner bill issuance.
  - Fixed quotation-to-invoice period handoff (`initialPeriodFrom`, `initialPeriodUntil`) and modal closure across `CustomerInvoicesPage.tsx`, `RentalInvoicesAndBillsPage.tsx`, `RentalQuotationPreviewModal.tsx`, and `RentalInvoiceCreateModal.tsx`.

### 3. Cross-Module Auditing Fixes (H6–H9, M4–M9, L3)
- **H6**: Updated `Finance\Services\AgingReportService` to filter soft-deleted invoices, scope subqueries by `organization_unit_id`, qualify `credit_source_type` joins, use `TimezoneResolverInterface`, and convert multi-currency balances using `exchange_rate` with `by_currency` summaries.
- **H7**: Fixed `Reporting\Services\CashierReportService` to select `payments.tenant_id` / `payments.organization_unit_id` and resolve dates via `TimezoneResolverInterface`.
- **H8**: Fixed `Reporting\Services\DashboardSummaryService` to compute overdue days in workspace timezone at `startOfDay()` and read `COALESCE(balances.remaining_amount, invoices.balance_due)`.
- **H9**: Updated `Reporting\Services\DetailedVehicleServiceReportService` to exclude `cancelled`, `void`, and `reversed` invoices and qualify tenant joins.
- **M4–M9, L3**: Updated `VoucherQueryService`, `PromotionCardActivityService`, `PromotionOfferService`, `PromotionCardService`, `PromotionRuntimeService`, `UpcomingServicesReportService`, `WarehouseItemAvailabilityLookup`, `PayrollJournalPostingService`, `PayRunExecutionService`, `PayrollPayRunController`, `PurchaseAdjustmentAllocationLedger`, `PurchaseAdjustmentAllocationService`, `GoodsReceiptNoteService`, and `PurchaseInvoiceRestorationHandler`.

## Verification
- `php vendor/bin/pint --test`: passed (0 style issues).
- `php artisan test` (default `.env`, `APP_TIMEZONE=Asia/Colombo`, SQLite): 1,731 passed (18,468 assertions), including new regression coverage in `RentalBillingDocumentTest` and `FinanceEnterpriseCoreTest`.
- `npx eslint resources/js`: passed (0 errors, 0 warnings).
- `npx tsc --noEmit`: passed (0 errors).
- `npm run build`: passed cleanly (`vite build`, 820 modules).
- `npx vitest run --pool=forks --maxWorkers=1 resources/js/modules/vehicle-rental/`: 39/39 files, 211/211 tests passed (including new `AgreementFinancialSummaryPanel` queued adjustments and `OwnerSettlementModal` excess-deduction deferral coverage).
