# 2026-12-20 Customer Invoice & Owner Bill Workflow Standardization

## Context & Objectives
Standardized the Customer Invoice (AR) and Vehicle Owner Bill (AP) preview, list register, and generation wizard workflows across `VehicleRental` so both sides share a consistent look and feel, 4-step wizard structure, inputs, validation, and post-create actions, while fixing calculation, state-lifecycle, and terminology defects.

### Key Changes
1. **Backend Preview & Settlement Parity**:
   - Aligned `TwoStageInvoicingService::previewQuotationDocument()` with `RentalBillingDocumentService::previewQuotation()` and `TaxedSourceInvoiceFactory` so unfinalized cycle quotation previews compute Tax Module taxes, pre-tax `line_total`, and reviewed `gross_subtotal` / `discount_total` inclusive of queued `AgreementAdjustment`s and confirmed `CustomerRecovery` allocations.
   - Added optional `notes` persistence to `OwnerSettlementBillRequest` and `OwnerSettlementBillingService::generateOwnerSettlementBill()`, plus `due_date`/`notes` validation on `owner-bill-preview` in `RentalBillingDocumentRequest` and `charts`, `expense_allocations`, and `document_preview` payloads on `OwnerSettlementBillingService::previewOwnerSettlementBill()`.
2. **Unified Register View (`RentalBillingListView.tsx`)**:
   - Unified `CustomerInvoicesPage.tsx`, `SupplierBillsPage.tsx`, and both tabs of `RentalInvoicesAndBillsPage.tsx` onto a shared `RentalBillingListView` with consistent 5-card KPIs (including `Drafts` and visible summary error alerts), debounced search without double-fetching, party `LookupSelect` (`loadOnOpen`), `Reset`, `Due Date`/`Paid` columns, `doc.gross_amount`, and draft Edit/Void dialogs.
   - Scoped `RentalInvoicesAndBillsPage.tsx` header actions to the active tab and explicitly closed `billPreviewOpen` on simulation handoff in `SupplierBillsPage.tsx`.
3. **Unified `wide` Preview Modals (`RentalBillingPreviewShell.tsx`)**:
   - Upgraded `RentalQuotationPreviewModal.tsx` and `RentalOwnerBillPreviewModal.tsx` to a shared `wide` (`max-w-4xl`) shell with `loadOnOpen`, clean reset on close/reopen, normalized quantities with units, driver attribution, backend `tax_rate`, and clean single-path handoff into the generation wizard.
4. **Unified 4-Step Generation Wizard (`RentalBillingWizardShell.tsx`)**:
   - Unified Customer (`BillingCycleWizardModal.tsx`) and Owner (`OwnerSettlementModal.tsx`) generation under a shared 4-step `wide` wizard (`Setup & Period`, `Running Charts`, `Additions & Deductions`, `Review & Finalize`) with inline Agreement `LookupSelect` (`loadOnOpen`) when not preselected (eliminating the 2-modal `RentalInvoiceCreateModal` hop), `RentalCycleDocumentPreview` for both Customer and Owner, inline queued adjustment creation/voiding, and unified post-create actions (`View Document`, `Print / PDF`, `Approve Draft`, `Statement PDF/Print`).
   - Fixed `BillingCycleWizardModal.tsx` stale-cycle reset across reopen, safe clamped period defaults (`computeSafeBillingPeriod`) and `min`/`max` date constraints, auto-syncing running charts on step advance, working `Cancel Draft Cycle`, human-readable `formatBillingModeLabel`, and clickable invoice references.
   - Fixed `OwnerSettlementModal.tsx` terminology (`Vehicle Owner Bill` / `Owner Payable Voucher`), missing `currency` prop on `unapplied_deductions` `<MoneyDisplay>`, `DecimalMath` excess-deduction deferral, `Notes` input, and supplier tax-profile conflict recovery.
   - Removed the duplicate `+ New Billing Cycle` action for Owner agreements in `AgreementFinancialSummaryPanel.tsx`.

## Modified & Created Files Summary

| File | Change Description |
|---|---|
| [OwnerSettlementBillRequest.php](file:///d:/project-new/AutoERP/app/Modules/VehicleRental/Http/Requests/OwnerSettlementBillRequest.php) | Added optional `notes` validation rule and guarded `due_date` `after_or_equal:invoice_date` when `invoice_date` is present. |
| [RentalBillingDocumentRequest.php](file:///d:/project-new/AutoERP/app/Modules/VehicleRental/Http/Requests/RentalBillingDocumentRequest.php) | Added `due_date` and `notes` rules for `owner-bill-preview` and guarded `due_date` `after_or_equal:invoice_date` when `invoice_date` is present. |
| [BillingCycleRequest.php](file:///d:/project-new/AutoERP/app/Modules/VehicleRental/Http/Requests/BillingCycleRequest.php) | Guarded `due_date` `after_or_equal:invoice_date` when `invoice_date` is present. |
| [OwnerSettlementBillingService.php](file:///d:/project-new/AutoERP/app/Modules/VehicleRental/Services/OwnerSettlementBillingService.php) | Persisted user `notes` on owner bill creation and returned `charts`, `expense_allocations`, `uses_configured_withholding`, and `document_preview` in settlement preview. |
| [RentalBillingDocumentService.php](file:///d:/project-new/AutoERP/app/Modules/VehicleRental/Services/RentalBillingDocumentService.php) | Aligned `previewQuotation()` with `TaxedSourceInvoiceFactory`, confirmed `CustomerRecovery` allocations, queued `AgreementAdjustment`s, `discount_amount` lines, and driver/vehicle attribution. |
| [TwoStageInvoicingService.php](file:///d:/project-new/AutoERP/app/Modules/VehicleRental/Services/TwoStageInvoicingService.php) | Updated `previewQuotationDocument()` to compute Tax Module taxes, pre-tax line totals, and reviewed gross/discount subtotals. |
| [RentalQuotationPreviewTest.php](file:///d:/project-new/AutoERP/app/Modules/VehicleRental/Tests/RentalQuotationPreviewTest.php) | Added regression test for Tax Module taxes, queued adjustments, recoveries, pooled tolls, and driver attribution in agreement & cycle quotation previews. |
| [RentalBillingDocumentTest.php](file:///d:/project-new/AutoERP/app/Modules/VehicleRental/Tests/RentalBillingDocumentTest.php) | Added regression test for owner settlement `notes` persistence and preview `charts` / `expense_allocations` / `document_preview`. |
| [agreementApi.ts](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/agreementApi.ts) | Added `other_deductions` on `BillingCycleDocumentPreview` and `notes` on `generateOwnerSettlementBill`. |
| [rentalBillingApi.ts](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/rentalBillingApi.ts) | Extended preview interfaces (`tax_rate`, `unit`, `tax_amount`, `charts`, `expense_allocations`, `document_preview`). |
| [billingPresentation.ts](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/billingPresentation.ts) | Added `formatBillingModeLabel`, `trimDecimalTrailingZeros`, `formatQuantityWithUnit`, and `computeSafeBillingPeriod`. |
| [RentalCycleDocumentPreview.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalCycleDocumentPreview.tsx) | Rendered optional `other_deductions` summary row for owner bill deductions. |
| [RentalBillingDocumentDetailModal.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalBillingDocumentDetailModal.tsx) | Forwarded updated detail payload in `onDocumentUpdated` so issued-document status stays synchronized. |
| [RentalBillingListView.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalBillingListView.tsx) | Created shared register list, 5-card KPI strip, filter bar, and draft edit/void modals. |
| [RentalBillingPreviewShell.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalBillingPreviewShell.tsx) | Created shared `wide` preview modal shell and document summary card. |
| [RentalBillingWizardShell.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalBillingWizardShell.tsx) | Created shared 4-step `wide` wizard shell, queued adjustments manager, and post-create action panel with synced status. |
| [RentalQuotationPreviewModal.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalQuotationPreviewModal.tsx) | Refactored onto `RentalBillingPreviewShell` with Tax Module rate, units, drivers, reset, and single `onCreateInvoice` handoff. |
| [RentalOwnerBillPreviewModal.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalOwnerBillPreviewModal.tsx) | Refactored onto `RentalBillingPreviewShell` with normalized quantities, Tax column parity, drivers, and reset on close. |
| [BillingCycleWizardModal.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/BillingCycleWizardModal.tsx) | Refactored onto `RentalBillingWizardShell` with inline agreement lookup, safe dates, auto-sync charts across step jumps, draft cancellation, clickable invoice refs, and post-create actions. |
| [OwnerSettlementModal.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/OwnerSettlementModal.tsx) | Refactored onto `RentalBillingWizardShell` with 4 steps (separate Step 1 & Step 4 forms avoiding nested `<form>`), `Notes`, `DecimalMath` deferral, `currency` prop fix, WHT tax-profile helper, and `RentalCycleDocumentPreview`. |
| [RentalInvoiceCreateModal.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalInvoiceCreateModal.tsx) | Delegated directly to `BillingCycleWizardModal` to remove the 2-modal hop. |
| [CustomerInvoicesPage.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/CustomerInvoicesPage.tsx) | Unified onto `RentalBillingListView` and direct `BillingCycleWizardModal`. |
| [SupplierBillsPage.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/SupplierBillsPage.tsx) | Unified onto `RentalBillingListView` (`doc.gross_amount`) and explicit preview modal close. |
| [RentalInvoicesAndBillsPage.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalInvoicesAndBillsPage.tsx) | Unified onto `RentalBillingListView` for AR/AP tabs and scoped header buttons to the active tab. |
| [AgreementFinancialSummaryPanel.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/AgreementFinancialSummaryPanel.tsx) | Restricted `+ New Billing Cycle` to customer agreements, formatted billing mode, and made cycle invoice references clickable. |
| [CustomerInvoicesPage.test.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/CustomerInvoicesPage.test.tsx), [SupplierBillsPage.test.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/SupplierBillsPage.test.tsx), [RentalInvoicesAndBillsPage.test.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalInvoicesAndBillsPage.test.tsx), [RentalQuotationPreviewModal.test.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/RentalQuotationPreviewModal.test.tsx), [BillingCycleWizardModal.test.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/BillingCycleWizardModal.test.tsx), [OwnerSettlementModal.test.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/OwnerSettlementModal.test.tsx), [AgreementFinancialSummaryPanel.test.tsx](file:///d:/project-new/AutoERP/resources/js/modules/vehicle-rental/AgreementFinancialSummaryPanel.test.tsx) | Updated assertions for standardized terminology/AbortSignal/tab-scoped buttons and added regression tests for all fixed behaviors. |

## Verification & Quality Gate Results
- `php vendor/bin/pint --test`: **passed** (0 style violations).
- `php artisan test` (default `.env`, SQLite): **1,736 passed (18,579 assertions)**, 0 failed.
- `npx tsc --noEmit` (`NODE_OPTIONS=--max-old-space-size=4096`): **passed** (0 errors).
- `npx eslint resources/js`: **passed** (0 errors, 0 warnings).
- `npm run build`: **passed** (`vite build`, 822 modules transformed, built in 2.42s).
- `npx vitest run --pool=forks --maxWorkers=1`: **189 passed (189 test files, 856 tests, 0 failures)**.
- `phpunit.mysql.xml`: Not executed in this session (requires live MySQL test database credentials; no schema migrations were modified).

## Author & Maintainer Signature
- **Lead Architect & Developer:** Kasun Vimarshana
- **Email:** kasunvmail@gmail.com
- **Phone:** +94713525253
- **Repository:** https://github.com/kasunvimarshana/AutoERP
