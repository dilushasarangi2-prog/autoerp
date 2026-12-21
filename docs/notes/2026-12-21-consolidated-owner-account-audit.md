# AutoERP audit and consolidated rental accounts

Reviewed the working tree based on `3e9113bed` on 21 December 2026. The [change record](../changes/2026-12-21-consolidated-owner-accounts.md) lists the implementation and checks.

## Choosing a report

Open **Vehicle Rental → Reports → Supplier Payables & Financial Performance**. The existing owner reports now offer two ways to group the same documents. Vehicle remains the default. Choose **Owner (combined vehicles)** for a single account per supplier and currency.

| Task | Report and filters | What to check |
| --- | --- | --- |
| Prepare the payment list | Owner Balance Review, grouped by owner, closing status Payable | The closing balance includes earlier unpaid activity. Confirm that credits on other vehicles belong in the selected scope before making payment decisions. The report makes no allocation or payment. |
| Investigate a difference | Choose Needs reconciliation, then use the existing disbursement ledger and Rental Document Reconciliation | Compare posting, allocation and reversal dates. Check missing owners, currency evidence and unresolved vehicle links. |
| Explain one supplier's monthly account | Owner Statement of Accounts, grouped by owner, one supplier, first and last day of the month | Check the owner, currency, selected agreement or vehicle and recorded adjustment names before sharing the PDF. The date beside a charge is the accounting date. The description shows the supply period where recorded. |
| Trace one vehicle | Use the same period and switch to Vehicle | Check quantity, rate, line details and the share of each payment applied to each bill. A single fleet payment can appear on multiple vehicle statements. |
| Answer a customer query | Customer Balance Review or Customer Statement by Agreement | A customer agreement can involve replacement vehicles. Its receivable is separate from the owner's payable. |

The owner and vehicle selectors depend on the respective module and view permissions. Selecting an agreement narrows the balance. Users with agreement access and no supplier lookup can select an agreement and explicitly include all agreements for that owner. A vehicle filter still applies. Generate again after changing filters. A preview or download covers every matching page, including all matching currencies.

## What the sample establishes

The supplied single page is an October 2026 statement issued on 3 December. It has one lessor, six vehicle references, six supply periods, a settlement, 13 deductions and a zero closing balance. The blank brought-forward field does not establish a zero opening. The printed settlement mentions one registration and does not document how the payment was allocated. The regression fixture uses synthetic names, a known zero opening and six explicit allocations to demonstrate the same totals.

| Evidence | Signed amount | Treatment |
| --- | ---: | --- |
| Six charges of 140,000, 180,000, 110,000 and three of 250,000 | 1,180,000.00 | One row per bill before document deductions and withholding, including any ordinary tax |
| Settlement | −968,949.00 | One voucher per allocation date and activity, limited to the selected bills |
| Four services and one tyre | −75,385.00 | Recorded deductions |
| Two day-based deductions | −17,666.00 | Recorded deductions |
| Six withholding entries | −118,000.00 | Recorded withholding, with no assumed percentage |
| Net movement | 0.00 | Settled only if the known opening is zero |

The sample groups withholding and day deductions under repairs. The owner copy identifies them individually and totals all reductions at 211,051.00. The staff review separates 93,051.00 of other deductions from 118,000.00 withheld. The description on a standalone credit is its document kind and its own reference. A deduction embedded in a bill uses that bill's reference and effective date. The system cannot infer a separate credit number or service date from an adjustment name.

## End-to-end findings

| Classification | Scope and evidence | Consequence |
| --- | --- | --- |
| Resolved | The internal owner ledger included tender information. The restricted printable report produced six separate balances. The new grouping in [RentalAccountStatementService](../../app/Modules/VehicleRental/Services/RentalAccountStatementService.php) combines only selected allocations per voucher, activity, date, owner and currency. | The owner receives a single account per currency without cheque numbers, payment instruments, internal keys or adjustment review comments. The ledger retains allocation evidence for staff. |
| Resolved | [Invoice](../../app/Modules/Invoice/Models/Invoice.php) permits legacy documents without a party identifier or currency. A regression with four such documents initially returned zero reconciliation rows. | The combined view isolates each incomplete document by reference, marks the balance pending and excludes it from known totals. A missing vehicle alone does not invalidate a known owner balance. An explicit vehicle filter excludes unresolved vehicles. |
| Resolved | Closing status was available only per vehicle in staff review. | Status now follows the chosen grouping. Payable and credit totals are computed across all matching accounts before paging. Opposite vehicle balances can offset within an owner account. Neither different owners nor different currencies offset. |
| Current defect | [CashierReportService](../../app/Modules/Reporting/Services/CashierReportService.php) formats method, allocation and total amounts as floats with two decimal places. A three-place amount such as 10.123 displays as 10.12. | Separate Reporting follow-up. Check currency-specific presentation and mixed-currency totals before changing its contract. The rental reports use DecimalMath. |
| Verification gap | [RentalInvoiceQuery](../../app/Modules/VehicleRental/Services/RentalInvoiceQuery.php) uses SQL LIKE patterns with underscores for source families. The PHP legacy resolver tests literal prefixes. | Review imported source codes for near matches before narrowing shared invoice selection. No production data was inspected. |
| Verification gap | The existing statement reader batches documents in groups of 200 through the cutoff. Account grouping and detailed statement rows are held in memory before pagination. | The 5,000-row export guard limits output. It does not bound historical work. Rehearse on representative high-volume tenants before setting a response-time target. |
| Decision required | No supplier-to-login entitlement was found in Auth, User or Supplier. | Authorized staff prepare owner copies. An external self-service portal would need verified supplier membership, revocation and separate server-enforced access. No additional role was granted. |

## Workflow trace

1. [Providers](../../bootstrap/providers.php), [rental routes](../../app/Modules/VehicleRental/Routes/api.php), [frontend routes](../../resources/js/app/router.tsx) and the [report hub](../../resources/js/modules/vehicle-rental/RentalReportsPage.tsx) establish availability. All 24 rental report routes checked have authentication, current user, tenant, required organization, rental feature and report permission middleware. The owner copy also requires owner agreement view permission and a single supplier on screen and export.
2. Reservations, handover, replacement and returns create operational evidence. VehicleUse preserves custody changes. Running charts remain optional. [RentalWorkReportService](../../app/Modules/VehicleRental/Services/RentalWorkReportService.php) already serves dispatch, return, renewal, billing, deposit and recovery queues. Those events alone create no payable.
3. [OwnerSettlementBillingService](../../app/Modules/VehicleRental/Services/OwnerSettlementBillingService.php) combines agreed charges, reviewed adjustments, expense deductions, reimbursements and withholding. Customer billing remains in TwoStageInvoicingService. [VehicleProfitabilityReportService](../../app/Modules/VehicleRental/Services/VehicleProfitabilityReportService.php) removes reimbursement from lease cost. Using its margin as an owner balance would omit payable reimbursements.
4. [RentalReportDocuments](../../app/Modules/VehicleRental/Services/RentalReportDocuments.php) loads scoped supplier invoices and source evidence, currency snapshots, posting plans, allocations and reversals. RentalBillingDocumentService verifies agreement parties and prefers the recorded registration. The signed net invoice remains authoritative. Splitting off deductions for display leaves the closing calculation unchanged. Credits and reversals contribute once on their respective dates.
5. Earlier movements establish the opening. Allocation dates can precede a bill's posting date. A tested cutoff on 4 October closes at 60.00. Including the 6 October posting yields 140.00. Reversal evidence that cannot be dated leaves affected balances pending. The separate [reconciliation report](../../app/Modules/VehicleRental/Services/RentalReconciliationReportService.php) checks invoice plans, control accounts, journals and balances.
6. [RentalFinancialReportTables](../../app/Modules/VehicleRental/Services/RentalFinancialReportTables.php) builds the same rows for the screen, print, HTML and PDF. The portrait owner copy separates individual amounts from section totals. Staff review uses landscape. The separate Reporting catalogue retains its eight rental registers.

## Project-wide coverage

The structural review covered the 5,625 tracked paths at the starting revision. The deeper manual trace followed rental operations and their dependencies. Automated coverage and source counts do not prove every business rule in every module.

| Check | Result |
| --- | --- |
| Provider and route inventory | 32 modules registered. Laravel returned 1,272 routes, including 153 rental actions. No duplicate domain, method and URI tuples. PHP reflection resolved all 1,262 module actions to public methods. |
| Model and migration inventory | 308 module migration files. All 295 distinct explicit model table names matched literal table creations. All 28 rental table creations matched explicit model mappings. Convention-derived names were outside this comparison. |
| Source inventory | 2,735 module PHP files outside tests and migrations, 198 module PHP test files and 190 frontend test files. Rental accounted for 232 production PHP files and 52 module PHP test files. |
| Query review | 280 direct table calls and 338 selected raw query helpers across modules. Promotion and Reporting accounted for 183 direct calls. Rental had zero direct calls and two scoped grouped counts in TwoStageInvoicingService. These counts are review leads. |
| Monetary review | The three explicit float conversions found in rental production PHP handle baseline working hours. Overtime pricing and the account calculations use decimal arithmetic. |
| Governance | SHA-256 hashes of the four rules files matched. No migrations, posted financial records, permissions or external delivery mechanisms changed. |
| Documentation | Repository-wide Markdown lint found 3,749 issues in 283 existing files. Both new records passed targeted lint. Preserve the append-only change history during any documentation cleanup. |

To reproduce the inventory, group `git ls-files` by module and compare the provider list with the actions in `php artisan route:list --json`. Count literal `DB::table(` calls and the helpers `DB::raw`, `selectRaw`, `whereRaw`, `orderByRaw` and `groupByRaw` outside tests and migrations. See the change record for live verification and limits.
