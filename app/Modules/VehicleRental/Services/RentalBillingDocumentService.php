<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\Invoice\Constants\InvoiceTaxMetadata;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\Enums\AdjustmentEffect;
use Modules\Invoice\Enums\AdjustmentType;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceLineType;
use Modules\Invoice\Enums\InvoicePartyType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceAdjustment;
use Modules\Invoice\Models\InvoiceLine;
use Modules\Invoice\Services\InvoiceFinancialPresentation;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Invoice\Services\TaxedSourceInvoiceFactory;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Models\PaymentAllocation;
use Modules\Tenant\Models\TenantModel;
use Modules\Tenant\Services\TenantEntitlementService;
use Modules\User\Services\UserAccessResolver;
use Modules\VehicleRental\Constants\OperationalFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\BaseChargeSource;
use Modules\VehicleRental\Enums\BaseRentPolicy;
use Modules\VehicleRental\Enums\BillingCycleItemCategory;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Enums\RentalDocumentBalanceStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\UsageChargeSource;
use Modules\VehicleRental\Enums\VehicleUseStatus;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\BillingCycleChart;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\CustomerBaseCharge;
use Modules\VehicleRental\Models\CustomerUsageCharge;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\OwnerBaseCharge;
use Modules\VehicleRental\Models\OwnerUsageCharge;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleRentalReassignment;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class RentalBillingDocumentService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly RentalInvoiceQuery $rentalInvoices,
        private readonly UserAccessResolver $access,
        private readonly RentalCalendar $calendar,
        private readonly RentalAuthorization $authorization,
        private readonly InvoiceStatusService $statusService,
        private readonly RentalDocumentSettlement $settlement,
        private readonly TwoStageInvoicingService $invoicingService,
        private readonly InvoiceFinancialPresentation $financialPresentation,
        private readonly RentalChargeDocuments $chargeDocuments,
        private readonly BaseRentPreview $baseRentPreview,
        private readonly RentalDriverPricing $driverPricing,
        private readonly RentalAirConditioningPricing $airConditioningPricing,
        private readonly OwnerSettlementBillingService $ownerSettlementBillingService,
        private readonly TenantEntitlementService $entitlements,
        private readonly MileageAllowance $mileage,
        private readonly TaxedSourceInvoiceFactory $invoiceFactory,
    ) {}

    /**
     * Build base query strictly scoped to tenant and rental operations.
     */
    public function baseRentalInvoiceQuery(AgreementContext $context): Builder
    {
        return $this->rentalInvoices->forContext($context);
    }

    public function listDocuments(AgreementContext $context, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $today = $this->calendar->today($context)->toDateString();
        $direction = $filters['direction'] ?? null;
        $query = $this->baseRentalInvoiceQuery($context)
            ->whereIn('direction', $this->visibleDirections($context, $direction));

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('invoice_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('invoice_date', '<=', $filters['date_to']);
        }

        if (! empty($filters['party_id'])) {
            $query->where('party_id', (int) $filters['party_id']);
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($search): void {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('party_name_snapshot', 'like', "%{$search}%")
                    ->orWhere('party_code_snapshot', 'like', "%{$search}%")
                    ->orWhere(fn (Builder $side) => $side->where('direction', InvoiceDirection::Outbound)
                        ->where('party_type', InvoicePartyType::Customer)
                        ->whereHas('customer', fn (Builder $party) => $party
                            ->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))
                    ->orWhere(fn (Builder $side) => $side->where('direction', InvoiceDirection::Inbound)
                        ->where('party_type', InvoicePartyType::Supplier)
                        ->whereHas('supplier', fn (Builder $party) => $party
                            ->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))
                    ->orWhereHas('sources', function (Builder $sq) use ($search): void {
                        $sq->whereColumn('invoice_sources.organization_unit_id', 'invoices.organization_unit_id')
                            ->where('source_document_number', 'like', "%{$search}%");
                    });
            });
        }

        if (! empty($filters['agreement_id'])) {
            $agreementId = (int) $filters['agreement_id'];
            $query->where(function (Builder $invoices) use ($context, $direction, $agreementId): void {
                $invoices->whereIn('invoices.id', []);
                foreach ($this->visibleDirections($context, $direction) as $visibleDirection) {
                    $model = $visibleDirection === InvoiceDirection::Outbound->value ? CustomerAgreement::class : OwnerAgreement::class;
                    $agreement = $model::query()->forContext($context->tenantId, $context->organizationUnitId)->find($agreementId);
                    if ($agreement !== null) {
                        $invoices->orWhereIn('invoices.id', $this->rentalInvoices->forAgreement($context, $agreement)->select('invoices.id'));
                    }
                }
            });
        }

        if (! empty($filters['balance_status'])) {
            $this->settlement->filter($query, RentalDocumentBalanceStatus::from($filters['balance_status']), $today);
        }

        $query->with([
            'customer',
            'supplier',
            'currency',
            'balance',
            'adjustments',
            'lines',
            'sources',
        ])
            ->orderByDesc('invoice_date')
            ->orderByDesc('id');

        $paginated = $query->paginate($perPage);

        $contexts = $this->bulkLoadRentalContexts($context, $paginated->getCollection());

        return $paginated->through(function (Invoice $invoice) use ($contexts, $today): array {
            return $this->formatDocumentItem($invoice, $contexts[$invoice->id] ?? null, $today);
        });
    }

    public function getSummary(AgreementContext $context): array
    {
        $directions = $this->visibleDirections($context);
        $today = $this->calendar->today($context)->toDateString();

        $outbound = [
            'total_invoiced' => '0.000000',
            'total_collected' => '0.000000',
        ];
        $inbound = [
            'total_gross_billed' => '0.000000',
            'total_wht_withheld' => '0.000000',
            'total_net_paid' => '0.000000',
        ];
        $defaults = [
            'total_outstanding' => '0.000000',
            'overdue_amount' => '0.000000',
            'draft_amount' => '0.000000',
        ];
        $byCurrency = [];
        $counts = [];
        $settlementStatuses = $this->statusService->settlementStatuses();

        $invoices = $this->baseRentalInvoiceQuery($context)
            ->whereIn('direction', $directions)
            ->where('invoice_type', '!=', InvoiceType::Credit)
            ->whereIn('status', [...$settlementStatuses, InvoiceStatus::Draft, InvoiceStatus::Approved])
            ->with(['currency', 'balance', 'adjustments', 'lines'])
            ->lazyById(250, 'invoices.id', 'id');

        foreach ($invoices as $invoice) {
            $side = $invoice->direction->value;
            $code = $invoice->currency_code_snapshot ?? $invoice->currency?->code;
            $currencyKey = $invoice->currency_id ?? $code ?? '';
            $bucket = &$byCurrency[$side][$currencyKey];
            $bucket ??= [
                'currency_code' => $code,
                'decimal_places' => $invoice->currency?->decimal_places,
            ] + ($side === InvoiceDirection::Outbound->value ? $outbound : $inbound) + $defaults;
            $remaining = $this->settlement->remaining($invoice);
            if (! in_array($invoice->status->value, $settlementStatuses, true)) {
                $counts[$side]['draft_count'] = ($counts[$side]['draft_count'] ?? 0) + 1;
                $bucket['draft_amount'] = $this->math->add($bucket['draft_amount'], $invoice->grand_total);
                unset($bucket);

                continue;
            }

            $paid = (string) ($invoice->balance?->paid_amount ?? $invoice->paid_total);
            if ($side === InvoiceDirection::Outbound->value) {
                $bucket['total_invoiced'] = $this->math->add($bucket['total_invoiced'], (string) $invoice->grand_total);
                $bucket['total_collected'] = $this->math->add($bucket['total_collected'], $paid);
            } else {
                $withheld = $this->financialPresentation->withholdingDeducted($invoice);
                $deductions = $this->documentDeductions($invoice);
                $grossBilled = $this->math->sum([(string) $invoice->grand_total, $withheld, $deductions]);
                $bucket['total_gross_billed'] = $this->math->add($bucket['total_gross_billed'], $grossBilled);
                $bucket['total_net_paid'] = $this->math->add($bucket['total_net_paid'], $paid);
                $bucket['total_wht_withheld'] = $this->math->add($bucket['total_wht_withheld'], $withheld);
            }

            if ($this->math->isPositive($remaining)) {
                $bucket['total_outstanding'] = $this->math->add($bucket['total_outstanding'], $remaining);
                if ($this->settlement->status($invoice, $today) === RentalDocumentBalanceStatus::Overdue) {
                    $counts[$side]['overdue_count'] = ($counts[$side]['overdue_count'] ?? 0) + 1;
                    $bucket['overdue_amount'] = $this->math->add($bucket['overdue_amount'], $remaining);
                }
            }
            unset($bucket);
        }

        return [
            'customer_ar' => $this->currencySummary($outbound + $defaults, $byCurrency['outbound'] ?? [], $counts['outbound'] ?? []),
            'owner_ap' => $this->currencySummary($inbound + $defaults, $byCurrency['inbound'] ?? [], $counts['inbound'] ?? []),
        ];
    }

    private function currencySummary(array $defaults, array $buckets, array $counts): array
    {
        $buckets = array_values($buckets);
        usort($buckets, static fn (array $a, array $b): int => $a['currency_code'] <=> $b['currency_code']);
        $totals = match (count($buckets)) {
            0 => $defaults,
            1 => array_intersect_key($buckets[0], $defaults),
            default => array_fill_keys(array_keys($defaults), null),
        };

        return $totals + $counts + [
            'draft_count' => 0,
            'overdue_count' => 0,
            'by_currency' => $buckets,
        ];
    }

    public function getDocumentDetail(AgreementContext $context, int $invoiceId): array
    {
        $invoice = $this->baseRentalInvoiceQuery($context)
            ->with([
                'customer',
                'supplier',
                'currency',
                'balance',
                'lines' => fn ($query) => $query->orderBy('line_number'),
                'adjustments',
                'sources',
                'documentSnapshot',
            ])
            ->findOrFail($invoiceId);

        $this->visibleDirections($context, $invoice->direction->value);

        $contexts = $this->bulkLoadRentalContexts($context, collect([$invoice]));
        $rentalContext = $contexts[$invoice->id] ?? null;

        $canViewPaymentReceipt = $this->canViewPayments($context);
        $payments = $canViewPaymentReceipt ? $this->documentPayments($invoice)->all() : [];

        $status = $invoice->status instanceof InvoiceStatus ? $invoice->status : InvoiceStatus::from((string) $invoice->status);
        $isDraft = $status === InvoiceStatus::Draft;
        $isUnposted = in_array($status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true);
        $balanceDue = $this->settlement->remaining($invoice);
        $canRecordPayment = $this->settlement->isOpenCharge($invoice)
            && isset($rentalContext['agreement']['id'])
            && ($rentalContext['agreement']['status'] ?? null) !== AgreementStatus::Draft->value
            && ($rentalContext['agreement']['currency_id'] ?? null) === $invoice->currency_id
            && $this->entitlements->featureEnabled($context->tenantId, TenantFeature::PAYMENT);
        foreach ([PaymentPermission::PAYMENTS_CREATE, PaymentPermission::PAYMENTS_SUBMIT, PaymentPermission::PAYMENTS_APPROVE, PaymentPermission::PAYMENTS_POST, PaymentPermission::PAYMENTS_ALLOCATE, PaymentPermission::METHODS_VIEW] as $permission) {
            $canRecordPayment = $canRecordPayment && $this->access->can($context->actorId, $context->tenantId, $permission);
        }

        $kind = $invoice->direction === InvoiceDirection::Outbound ? AgreementKind::Customer : AgreementKind::Owner;
        $canBill = false;
        try {
            $this->authorization->assertBilling($context, $kind);
            $canBill = ! $invoice->invoice_type->belongsToRetiredSourceModule();
        } catch (AuthorizationException) {
            $canBill = false;
        }

        $lines = $invoice->lines->map(fn (InvoiceLine $line): array => [
            'id' => $line->id,
            'line_number' => (int) $line->line_number,
            'description' => $line->description,
            'formula' => $line->metadata['rental_formula'] ?? null,
            'generated_amount' => $line->metadata['rental_original_amount'] ?? null,
            'override_reason' => $line->metadata['rental_override_reason'] ?? null,
            'quantity' => (string) $line->quantity,
            'unit' => $line->uom_code_snapshot ?? $line->uom_name_snapshot ?? $line->metadata['rental_unit'] ?? null,
            'unit_price' => (string) $line->unit_price,
            'discount_amount' => (string) ($line->discount_amount ?? '0.000000'),
            'subtotal' => $this->math->mul($line->quantity, $line->unit_price),
            'tax_total' => $this->financialPresentation->ordinaryTaxForLine($line),
            'included_tax' => $this->financialPresentation->inclusiveTaxForLine($line),
            'tax_components' => $this->financialPresentation->ordinaryTaxComponents($line),
            'grand_total' => (string) $line->line_total,
            'charge_amount' => (string) $line->charge_amount,
            'deductions' => $line->metadata['rental_line_deductions'] ?? [],
            'line_type' => $line->line_type instanceof InvoiceLineType ? $line->line_type->value : (string) $line->line_type,
        ])->values()->all();

        $adjustments = $invoice->adjustments->map(fn (InvoiceAdjustment $adj): array => [
            'id' => $adj->id,
            'name' => $adj->name,
            'adjustment_type' => $adj->adjustment_type instanceof AdjustmentType ? $adj->adjustment_type->value : (string) $adj->adjustment_type,
            'effect' => $adj->effect instanceof AdjustmentEffect ? $adj->effect->value : (string) $adj->effect,
            'amount' => (string) $adj->amount,
            'description' => $adj->description,
            'rate_snapshot' => $adj->rate_snapshot !== null ? (string) $adj->rate_snapshot : null,
        ])->values()->all();

        $documentTotals = $this->financialPresentation->totals($invoice);
        $financialBreakdown = $this->documentBreakdown($invoice, $documentTotals);
        $financialBreakdown['balance_due'] = $balanceDue;

        $baseItem = $this->formatDocumentItem($invoice, $rentalContext, $this->calendar->today($context)->toDateString());
        $snapshot = $invoice->documentSnapshot;
        $customer = $invoice->direction === InvoiceDirection::Outbound;
        $canViewInvoice = $this->access->can($context->actorId, $context->tenantId, InvoicePermission::VIEW)
            && $this->entitlements->featureEnabled($context->tenantId, TenantFeature::INVOICE);

        return array_merge($baseItem, [
            'document_title' => $this->financialPresentation->rentalDocumentKind($invoice)->title(),
            'party' => [
                ...$baseItem['party'],
                'name' => ($customer ? $snapshot?->buyer_legal_name : $snapshot?->seller_legal_name) ?: $baseItem['party']['name'],
                'phone' => $snapshot === null ? $baseItem['party']['phone'] : ($customer ? $snapshot->buyer_phone : $snapshot->seller_phone),
                'address' => $customer ? $snapshot?->buyer_address : $snapshot?->seller_address,
                'email' => $customer ? $snapshot?->buyer_email : $snapshot?->seller_email,
                'tin' => $customer ? $snapshot?->buyer_tin : $snapshot?->seller_tin,
                'vat_registration_number' => $customer ? $snapshot?->buyer_vat_registration_number : $snapshot?->seller_vat_registration_number,
                'svat_registration_number' => $customer ? $snapshot?->buyer_svat_registration_number : $snapshot?->seller_svat_registration_number,
            ],
            'supply_date' => $snapshot?->supply_date?->toDateString(),
            'supply_period_start' => $snapshot?->supply_period_start?->toDateString(),
            'supply_period_end' => $snapshot?->supply_period_end?->toDateString(),
            'lines' => $lines,
            'adjustments' => $adjustments,
            'payments' => $payments,
            'telematics' => $this->documentTelematics($context, $invoice),
            'financial_breakdown' => $financialBreakdown,
            'document_totals' => $documentTotals,
            'credits' => $this->financialPresentation->credits($invoice),
            'statement_url' => "/api/v1/vehicle-rental/billing/documents/{$invoice->id}/statement",
            'print_url' => "/api/v1/invoices/{$invoice->id}/print",
            'pdf_url' => "/api/v1/invoices/{$invoice->id}/pdf",
            'notes' => $invoice->notes,
            'cancellation_reason' => $invoice->cancellation_reason,
            'can_cancel' => $isUnposted && $canBill,
            'can_edit' => $isDraft && $canBill,
            'can_record_payment' => $canRecordPayment,
            'can_view_payment_receipt' => $canViewPaymentReceipt,
            'exchange_rate' => (string) $invoice->exchange_rate,
            'can_review_invoice' => $canViewInvoice,
            'can_print' => $canViewInvoice,
        ]);
    }

    public function getStatementData(AgreementContext $context, int $invoiceId): array
    {
        $invoice = $this->baseRentalInvoiceQuery($context)
            ->with([
                'customer',
                'supplier',
                'currency',
                'balance',
                'lines' => fn ($query) => $query->orderBy('line_number'),
                'adjustments',
                'sources',
                'documentSnapshot',
            ])
            ->findOrFail($invoiceId);

        $this->visibleDirections($context, $invoice->direction->value);

        $contexts = $this->bulkLoadRentalContexts($context, collect([$invoice]));
        $rentalContext = $contexts[$invoice->id] ?? [];
        $agreement = $rentalContext['agreement'] ?? null;
        $vehicle = $rentalContext['report_vehicle'] ?? null;
        $displayVehicle = $rentalContext['vehicle'] ?? $vehicle;
        $isCustomerInvoice = $invoice->direction === InvoiceDirection::Outbound;
        $party = $isCustomerInvoice ? $invoice->customer : $invoice->supplier;
        $snapshot = $invoice->documentSnapshot;
        $organizationName = $isCustomerInvoice ? $snapshot?->seller_legal_name : $snapshot?->buyer_legal_name;
        $partyAddress = $isCustomerInvoice ? $snapshot?->buyer_address : $snapshot?->seller_address;
        $currencyCode = $invoice->currency_code_snapshot ?? $invoice->currency?->code ?? '';
        $remaining = $this->settlement->remaining($invoice);
        $paid = (string) ($invoice->balance?->paid_amount ?? $invoice->paid_total ?? '0.000000');
        $posted = in_array($invoice->status->value, $this->statusService->settlementStatuses(), true);
        $unposted = in_array($invoice->status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true);

        $documentTotals = $this->financialPresentation->totals($invoice);
        $breakdown = $this->documentBreakdown($invoice, $documentTotals);
        $generated = $this->calendar->now($context);
        $balanceStatus = $this->settlement->status($invoice, $generated->toDateString());
        $operational = $this->statementOperationalContext($context, $invoice, $agreement, $breakdown, $displayVehicle);

        return [
            'header' => [
                'company_name' => $organizationName ?: (TenantModel::query()->find($context->tenantId)?->name ?? 'Vehicle Rental Operations'),
                'report_title' => $invoice->direction === InvoiceDirection::Outbound ? 'Customer Rental Billing Statement' : 'Vehicle Owner Bill Statement',
                'document_title' => $this->financialPresentation->rentalDocumentKind($invoice)->title(),
                'is_owner_statement' => ! $isCustomerInvoice,
                'cycle_number' => $invoice->invoice_number,
                'as_of_date' => $generated->toDateString(),
                'generated_at' => $generated->format('d/m/Y H:i:s T'),
                'status' => strtoupper($invoice->status instanceof InvoiceStatus ? $invoice->status->value : (string) $invoice->status),
                'status_label' => $this->settlement->label($invoice, $balanceStatus),
                'mode' => 'Single document',
                'finalization_mode' => 'Invoice or bill',
            ],
            'agreement' => [
                'id' => $agreement['id'] ?? null,
                'reference' => $agreement['reference'] ?? '—',
                'starts_on' => $agreement['starts_on'] ?? '—',
                'ends_on' => $agreement['ends_on'] ?? 'Open-ended',
                'period_from' => $invoice->documentSnapshot?->supply_period_start?->format('d/m/Y') ?? $invoice->invoice_date?->format('d/m/Y'),
                'period_until' => $invoice->documentSnapshot?->supply_period_end?->format('d/m/Y') ?? $invoice->invoice_date?->format('d/m/Y'),
                'has_supply_period' => $snapshot?->supply_period_start !== null && $snapshot->supply_period_end !== null,
                'currency' => $currencyCode,
                'currency_precision' => $invoice->currency?->decimal_places ?? 2,
                'vehicle_number' => $vehicle['registration_number'] ?? null,
            ],
            'party' => [
                'name' => ($isCustomerInvoice ? $snapshot?->buyer_legal_name : $snapshot?->seller_legal_name)
                    ?: ($invoice->party_name_snapshot ?: ($party?->display_name ?? $party?->name ?? 'Commercial Client')),
                'code' => $invoice->party_code_snapshot ?? $party?->code ?? $party?->customer_number ?? $party?->supplier_number ?? '—',
                'phone' => $snapshot === null
                    ? ($invoice->party_phone_snapshot ?? $party?->phone ?? $party?->mobile ?? '—')
                    : (($isCustomerInvoice ? $snapshot->buyer_phone : $snapshot->seller_phone) ?? '—'),
                'address' => $snapshot === null ? ($party?->billing_address ?? $party?->address ?? '—') : ($partyAddress ?? '—'),
            ],
            'financials' => [
                ...$breakdown,
                'document_totals' => $documentTotals,
                'total_billed_amount' => (string) $invoice->grand_total,
                'total_paid_amount' => $paid,
                'total_credit_amount' => (string) ($invoice->balance?->credit_allocated_amount ?? $invoice->credit_total),
                'unposted_amount' => $unposted ? $remaining : '0.000000',
                'balance_due' => $posted ? $remaining : '0.000000',
                'balance_label' => match (true) {
                    $unposted => 'Posted balance',
                    ! $posted => 'Closed balance',
                    $invoice->invoice_type === InvoiceType::Credit => 'Remaining credit',
                    $this->math->isNegative($remaining) => 'Overpayment balance',
                    $invoice->direction === InvoiceDirection::Outbound => 'Posted amount due from customer',
                    default => 'Posted amount payable to owner',
                },
            ],
            'invoices' => [
                'initial' => [
                    'number' => $invoice->invoice_number,
                    'date' => $invoice->invoice_date?->format('d/m/Y') ?? '—',
                    'total' => (string) $invoice->grand_total,
                    'paid' => $paid,
                    'status' => $invoice->status instanceof InvoiceStatus ? $invoice->status->value : (string) $invoice->status,
                ],
                'supplementary' => null,
                'final' => null,
            ],
            'vehicle_attributions' => $operational['vehicle_attributions'],
            'driver_attributions' => $operational['driver_attributions'],
            'charts' => $operational['charts'],
            'items' => $invoice->lines->map(fn (InvoiceLine $line) => [
                'id' => $line->id,
                'item_type' => $invoice->invoice_type === InvoiceType::Credit ? 'credit' : 'charge',
                'category' => 'rental_service',
                'description' => $line->description,
                'quantity' => (string) $line->quantity,
                'unit' => $line->uom_code_snapshot ?? $line->uom_name_snapshot ?? $line->metadata['rental_unit'] ?? null,
                'unit_rate' => (string) $line->unit_price,
                'amount' => (string) $line->line_total,
                'formula' => $line->metadata['rental_formula'] ?? null,
                'discount_amount' => (string) $line->discount_amount,
                'charge_amount' => (string) $line->charge_amount,
                'tax_amount' => $this->financialPresentation->ordinaryTaxForLine($line),
                'included_tax' => $this->financialPresentation->inclusiveTaxForLine($line),
                'deductions' => $line->metadata['rental_line_deductions'] ?? [],
                'vehicle_id' => null,
                'vehicle_number' => null,
                'driver_employee_id' => null,
                'driver_name' => null,
            ])->all(),
            'document_adjustments' => $invoice->adjustments->sortBy('id')->map(fn (InvoiceAdjustment $adjustment): array => [
                'name' => $adjustment->name,
                'description' => $adjustment->description,
                'type' => $adjustment->adjustment_type->value,
                'amount' => $adjustment->effect === AdjustmentEffect::Decrease
                    ? $this->math->sub('0', $adjustment->amount)
                    : (string) $adjustment->amount,
            ])->values()->all(),
            'document_payments' => ! $this->canViewPayments($context) ? [] : $this->documentPayments($invoice, settledOnly: true)
                ->map(fn (array $payment): array => [
                    'number' => $payment['payment_number'],
                    'payment_date' => $payment['payment_date'],
                    'date' => $payment['allocation_date'],
                    'method' => $payment['method_name'],
                    'reference' => $payment['reference'],
                    'description' => $payment['description'],
                    'amount' => $payment['allocated_amount'],
                ])->all(),
            'document_credits' => $this->financialPresentation->credits($invoice),
            'document_credit_note' => $invoice->invoice_type === InvoiceType::Credit,
            'document_payment_heading' => $isCustomerInvoice ? 'Payments received' : 'Disbursements to owner',
            'reassignments' => $operational['reassignments'],
        ];
    }

    /**
     * @return array{
     *     vehicle_attributions: list<array<string, mixed>>,
     *     driver_attributions: list<array<string, mixed>>,
     *     charts: list<array<string, mixed>>,
     *     reassignments: list<array<string, mixed>>,
     * }
     */
    private function statementOperationalContext(AgreementContext $context, Invoice $invoice, ?array $agreement, array $breakdown, ?array $displayVehicle = null): array
    {
        $sources = $invoice->sources->where('organization_unit_id', $context->organizationUnitId);
        $cycle = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('status', '!=', BillingCycleStatus::Cancelled)
            ->where(fn (Builder $q) => $q
                ->where('final_invoice_id', $invoice->id)
                ->orWhere('supplementary_invoice_id', $invoice->id)
                ->orWhere('initial_invoice_id', $invoice->id))
            ->orderByDesc('id')
            ->first(['id']);

        if ($cycle === null) {
            $cycleSource = $sources->first(fn ($row): bool => in_array((string) $row->source_type, RentalInvoiceQuery::CYCLE_SOURCES, true));
            if ($cycleSource !== null) {
                $cycle = BillingCycle::query()
                    ->forContext($context->tenantId, $context->organizationUnitId)
                    ->where('status', '!=', BillingCycleStatus::Cancelled)
                    ->find((int) $cycleSource->source_id, ['id']);
            }
        }

        if ($cycle !== null) {
            $cycleStatement = $this->invoicingService->getCycleStatementData($context, $cycle->id);

            return [
                'vehicle_attributions' => $cycleStatement['vehicle_attributions'] ?? [],
                'driver_attributions' => $cycleStatement['driver_attributions'] ?? [],
                'charts' => $cycleStatement['charts'] ?? [],
                'reassignments' => $cycleStatement['reassignments'] ?? [],
            ];
        }

        $isCustomer = $invoice->direction === InvoiceDirection::Outbound;
        $chartTypes = $isCustomer
            ? [RentalInvoiceQuery::CUSTOMER_CYCLE_CHART]
            : [RentalInvoiceQuery::OWNER_CYCLE_CHART, OwnerSettlementBillingService::CHART_SOURCE_TYPE];
        $chartIds = $sources->whereIn('source_type', $chartTypes)->pluck('source_id')->map(fn ($id): int => (int) $id);

        $usageSourceType = UsageChargeSource::forKind($isCustomer ? AgreementKind::Customer : AgreementKind::Owner)->value;
        $usageChargeIds = $sources->where('source_type', $usageSourceType)->pluck('source_id')->map(fn ($id): int => (int) $id)->all();
        if ($usageChargeIds !== []) {
            $usageModel = $isCustomer ? CustomerUsageCharge::class : OwnerUsageCharge::class;
            $usageChartIds = $usageModel::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->whereKey($usageChargeIds)
                ->pluck('running_chart_id')
                ->filter()
                ->map(fn ($id): int => (int) $id);
            $chartIds = $chartIds->concat($usageChartIds);
        }

        $chartIds = $chartIds->unique()->values()->all();
        $charts = $chartIds === []
            ? collect()
            : RunningChart::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->whereKey($chartIds)
                ->with(['vehicleUse.vehicle.make', 'vehicleUse.vehicle.model'])
                ->orderBy('starts_at')
                ->orderBy('id')
                ->get();

        $timezone = $this->calendar->timezone($context);
        $formattedCharts = $charts->map(fn (RunningChart $c): array => [
            'reference' => $c->reference ?? 'Chart unavailable',
            'starts_at' => $c->starts_at?->setTimezone($timezone)->format('d/m/Y H:i'),
            'ends_at' => $c->ends_at?->setTimezone($timezone)->format('d/m/Y H:i'),
            'commercial_km' => (string) ($c->commercial_km ?? '0.000000'),
            'normal_ot_minutes' => (int) ($c->normal_ot_minutes ?? 0),
            'double_ot_minutes' => (int) ($c->double_ot_minutes ?? 0),
            'triple_ot_minutes' => (int) ($c->triple_ot_minutes ?? 0),
            'night_outs' => (int) ($c->night_outs ?? 0),
            'driver_name' => $c->driver_name_snapshot,
            'vehicle_number' => $c->vehicleUse?->vehicle?->registration_number ?? $c->vehicleUse?->vehicle?->vehicle_number ?? 'Vehicle unavailable',
            'is_replacement' => $c->vehicleUse?->replaces_use_id !== null,
        ])->values()->all();

        $terms = [];
        if (isset($agreement['id'])) {
            $agrModel = $isCustomer
                ? CustomerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->find((int) $agreement['id'], ['id', 'terms'])
                : OwnerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)->find((int) $agreement['id'], ['id', 'terms']);
            $terms = $agrModel?->terms ?? [];
        }

        $normalOtRate = (string) ($terms['normal_ot_rate'] ?? '0.000000');
        $doubleOtRate = (string) ($terms['double_ot_rate'] ?? '0.000000');
        $tripleOtRate = (string) ($terms['triple_ot_rate'] ?? '0.000000');
        $nightOutRate = (string) ($terms['night_out_rate'] ?? '0.000000');

        $snapshot = $invoice->documentSnapshot;
        $periodDays = ($snapshot?->supply_period_start !== null && $snapshot?->supply_period_end !== null)
            ? max(1, $snapshot->supply_period_start->diffInDays($snapshot->supply_period_end) + 1)
            : 1;

        $vehicleAttributions = [];
        $chartsByVehicle = $charts->groupBy(fn (RunningChart $c): int => (int) ($c->vehicleUse?->vehicle_id ?? 0));
        $vehicleCount = $chartsByVehicle->count();
        $totalBaseRent = (string) ($breakdown['base_rent_amount'] ?? '0.000000');
        $totalChartsCount = max(1, $charts->count());
        $allocatedBaseRunning = '0.000000';
        $vehicleIndex = 0;
        foreach ($chartsByVehicle as $vehicleId => $vCharts) {
            $vehicleIndex++;
            $vehicle = $vCharts->first()->vehicleUse?->vehicle;
            $regNo = $vehicle?->registration_number ?? $vehicle?->vehicle_number ?? "Vehicle #{$vehicleId}";
            $makeModel = trim(($vehicle?->make?->name ?? '').' '.($vehicle?->model?->name ?? ''));
            $label = $makeModel === '' ? $regNo : $regNo.' · '.$makeModel;
            $vKm = '0.000000';
            $vNorm = 0;
            $vDbl = 0;
            $vTrp = 0;
            $vNights = 0;
            foreach ($vCharts as $vc) {
                $vKm = $this->math->add($vKm, (string) ($vc->commercial_km ?? '0'), 6);
                $vNorm += (int) ($vc->normal_ot_minutes ?? 0);
                $vDbl += (int) ($vc->double_ot_minutes ?? 0);
                $vTrp += (int) ($vc->triple_ot_minutes ?? 0);
                $vNights += (int) ($vc->night_outs ?? 0);
            }
            $vNormAmt = OvertimeCalculator::price($this->math, $vNorm, $normalOtRate);
            $vDblAmt = OvertimeCalculator::price($this->math, $vDbl, $doubleOtRate);
            $vTrpAmt = OvertimeCalculator::price($this->math, $vTrp, $tripleOtRate);
            $vOtAmt = $this->math->sum([$vNormAmt, $vDblAmt, $vTrpAmt]);
            $vNightAmt = $this->math->mul((string) $vNights, $nightOutRate, 6);
            if ($vehicleCount === 1) {
                $vBase = $totalBaseRent;
            } elseif ($vehicleIndex === $vehicleCount) {
                $vBase = $this->math->sub($totalBaseRent, $allocatedBaseRunning, 6);
            } else {
                $vBase = $this->math->div(
                    $this->math->mul($totalBaseRent, (string) $vCharts->count(), 6),
                    (string) $totalChartsCount,
                    6,
                );
                $allocatedBaseRunning = $this->math->add($allocatedBaseRunning, $vBase, 6);
            }

            $vehicleAttributions[] = [
                'vehicle_id' => (int) $vehicleId,
                'vehicle_number' => $regNo,
                'vehicle_label' => $label,
                'is_replacement' => $vCharts->contains(fn (RunningChart $vc): bool => $vc->vehicleUse?->replaces_use_id !== null),
                'charts_count' => $vCharts->count(),
                'custody_days' => $periodDays,
                'total_km' => $vKm,
                'normal_ot_hours' => $this->math->div((string) $vNorm, '60', 6),
                'double_ot_hours' => $this->math->div((string) $vDbl, '60', 6),
                'triple_ot_hours' => $this->math->div((string) $vTrp, '60', 6),
                'night_outs' => $vNights,
                'allocated_base_rent' => $vBase,
                'allocated_ot_amount' => $vOtAmt,
                'allocated_night_out_amount' => $vNightAmt,
                'subtotal' => $this->math->sum([$vBase, $vOtAmt, $vNightAmt]),
            ];
        }
        if ($vehicleAttributions === [] && $this->math->isPositive($totalBaseRent) && isset($displayVehicle['id'])) {
            $vehicleNo = (string) ($displayVehicle['registration_number'] ?? 'Assigned Vehicle');
            $makeModel = trim((string) ($displayVehicle['make_model'] ?? ''));
            $vehicleAttributions[] = [
                'vehicle_id' => (int) $displayVehicle['id'],
                'vehicle_number' => $vehicleNo,
                'vehicle_label' => $makeModel === '' ? $vehicleNo : $vehicleNo.' · '.$makeModel,
                'is_replacement' => false,
                'charts_count' => 0,
                'custody_days' => $periodDays,
                'total_km' => '0.000000',
                'normal_ot_hours' => '0.000000',
                'double_ot_hours' => '0.000000',
                'triple_ot_hours' => '0.000000',
                'night_outs' => 0,
                'allocated_base_rent' => $totalBaseRent,
                'allocated_ot_amount' => '0.000000',
                'allocated_night_out_amount' => '0.000000',
                'subtotal' => $totalBaseRent,
            ];
        }

        $driverAttributions = [];
        foreach ($charts->groupBy(fn (RunningChart $c): string => $c->driver_name_snapshot ?? 'Assigned Driver') as $driverName => $dCharts) {
            $dKm = '0.000000';
            $dNorm = 0;
            $dDbl = 0;
            $dTrp = 0;
            $dNights = 0;
            $dRef = '';
            $dEmpId = null;
            foreach ($dCharts as $dc) {
                $dKm = $this->math->add($dKm, (string) ($dc->commercial_km ?? '0'), 6);
                $dNorm += (int) ($dc->normal_ot_minutes ?? 0);
                $dDbl += (int) ($dc->double_ot_minutes ?? 0);
                $dTrp += (int) ($dc->triple_ot_minutes ?? 0);
                $dNights += (int) ($dc->night_outs ?? 0);
                if ($dc->driver_reference_snapshot) {
                    $dRef = $dc->driver_reference_snapshot;
                }
                if ($dc->driver_employee_id) {
                    $dEmpId = $dc->driver_employee_id;
                }
            }
            $dNormAmt = OvertimeCalculator::price($this->math, $dNorm, $normalOtRate);
            $dDblAmt = OvertimeCalculator::price($this->math, $dDbl, $doubleOtRate);
            $dTrpAmt = OvertimeCalculator::price($this->math, $dTrp, $tripleOtRate);
            $dNightAmt = $this->math->mul((string) $dNights, $nightOutRate, 6);

            $driverAttributions[] = [
                'driver_employee_id' => $dEmpId,
                'driver_name' => (string) $driverName,
                'driver_reference' => $dRef,
                'charts_count' => $dCharts->count(),
                'total_km' => $dKm,
                'normal_ot_hours' => $this->math->div((string) $dNorm, '60', 6),
                'normal_ot_amount' => $dNormAmt,
                'double_ot_hours' => $this->math->div((string) $dDbl, '60', 6),
                'double_ot_amount' => $dDblAmt,
                'triple_ot_hours' => $this->math->div((string) $dTrp, '60', 6),
                'triple_ot_amount' => $dTrpAmt,
                'night_outs' => $dNights,
                'night_out_amount' => $dNightAmt,
                'total_earnings' => $this->math->sum([$dNormAmt, $dDblAmt, $dTrpAmt, $dNightAmt]),
            ];
        }

        $reassignments = [];
        if (isset($agreement['id']) && $snapshot?->supply_period_start !== null && $snapshot?->supply_period_end !== null) {
            $fromInstant = CarbonImmutable::parse($snapshot->supply_period_start->toDateString(), $timezone)->utc()->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
            $untilInstant = CarbonImmutable::parse($snapshot->supply_period_end->toDateString(), $timezone)->addDay()->utc()->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
            $agrId = (int) $agreement['id'];

            $reassignments = VehicleRentalReassignment::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where(function (Builder $q) use ($isCustomer, $agrId): void {
                    if ($isCustomer) {
                        $q->where('customer_agreement_id', $agrId);
                    } else {
                        $q->where('previous_owner_agreement_id', $agrId)
                            ->orWhere('new_owner_agreement_id', $agrId);
                    }
                })
                ->where('occurred_at', '>=', $fromInstant)
                ->where('occurred_at', '<', $untilInstant)
                ->with(['previousVehicle', 'newVehicle', 'previousDriver', 'newDriver'])
                ->orderBy('occurred_at')
                ->get()
                ->map(fn (VehicleRentalReassignment $r): array => [
                    'id' => $r->id,
                    'type' => $r->reassignment_type->value,
                    'occurred_at' => $r->occurred_at?->setTimezone($timezone)->format('d/m/Y H:i'),
                    'reason' => $r->reason,
                    'previous_vehicle' => $r->previousVehicle?->registration_number ?? $r->previousVehicle?->vehicle_number,
                    'new_vehicle' => $r->newVehicle?->registration_number ?? $r->newVehicle?->vehicle_number,
                    'previous_driver' => $r->previousDriver?->display_name,
                    'new_driver' => $r->newDriver?->display_name,
                    'financial_status' => $r->financial_status->value,
                    'financial_delta' => (string) $r->financial_delta_amount,
                ])
                ->all();
        }

        return [
            'vehicle_attributions' => $vehicleAttributions,
            'driver_attributions' => $driverAttributions,
            'charts' => $formattedCharts,
            'reassignments' => $reassignments,
        ];
    }

    private function documentPayments(Invoice $invoice, bool $settledOnly = false): Collection
    {
        if ($invoice->party_id === null || $invoice->invoice_type === InvoiceType::Credit) {
            return collect();
        }

        $invoicePosted = in_array($invoice->status->value, $this->statusService->settlementStatuses(), true);
        if ($settledOnly && ! $invoicePosted) {
            return collect();
        }

        return PaymentAllocation::query()
            ->where('tenant_id', $invoice->tenant_id)
            ->where('organization_unit_id', $invoice->organization_unit_id)
            ->where('invoice_id', $invoice->id)
            ->when($settledOnly, fn (Builder $allocations) => $allocations->where('status', AllocationStatus::Active))
            ->withWhereHas('payment', fn (Builder|BelongsTo $payment) => $payment
                ->where('tenant_id', $invoice->tenant_id)
                ->where('organization_unit_id', $invoice->organization_unit_id)
                ->where('party_type', $invoice->party_type)
                ->where('party_id', $invoice->party_id)
                ->where('currency_id', $invoice->currency_id)
                ->where('direction', $invoice->direction === InvoiceDirection::Outbound ? PaymentDirection::Inbound : PaymentDirection::Outbound)
                ->when($settledOnly, fn (Builder $posted) => $posted
                    ->where('posting_status', PaymentPostingStatus::Posted)
                    ->where('document_status', PaymentDocumentStatus::Approved))
                ->with(['lines' => fn ($lines) => $lines->orderBy('line_number')]))
            ->orderBy('allocation_date', $settledOnly ? 'asc' : 'desc')
            ->orderBy('id', $settledOnly ? 'asc' : 'desc')
            ->get()
            ->map(function (PaymentAllocation $allocation) use ($invoice, $invoicePosted): array {
                $payment = $allocation->payment;
                $posted = $payment->posting_status === PaymentPostingStatus::Posted
                    && $payment->document_status === PaymentDocumentStatus::Approved;
                $applied = $invoicePosted && $posted && $allocation->status === AllocationStatus::Active;
                $description = PaymentSourceType::tryFrom((string) $payment->source_type)?->isRentalDeposit()
                    ? 'Security deposit applied' : null;
                $references = $payment->lines->flatMap(fn ($line) => [$line->reference_number, $line->instrument_number]);
                $statusLabel = match (true) {
                    $applied => 'Applied',
                    $allocation->status === AllocationStatus::Reversed => 'Reversed',
                    $allocation->status === AllocationStatus::Void || $payment->document_status === PaymentDocumentStatus::Voided => 'Void',
                    $payment->document_status === PaymentDocumentStatus::Reversed => 'Reversed',
                    $payment->document_status === PaymentDocumentStatus::Rejected => 'Payment rejected',
                    $payment->posting_status === PaymentPostingStatus::Failed => 'Posting failed',
                    in_array($invoice->status, [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed], true) => 'Document closed',
                    $posted => 'Pending allocation',
                    default => 'Awaiting posting',
                };

                return [
                    'id' => $allocation->id,
                    'payment_id' => $allocation->payment_id,
                    'payment_number' => $payment->payment_number,
                    'payment_date' => $payment->payment_date?->toDateString(),
                    'payment_document_status' => $payment->document_status->value,
                    'allocation_date' => $allocation->allocation_date?->toDateString(),
                    'method_name' => $payment->lines->pluck('payment_method_name_snapshot')->filter()->unique()->implode(', ') ?: 'Payment',
                    'reference' => $references->prepend($payment->reference_number)
                        ->filter(fn ($reference) => $reference !== null && trim($reference) !== '')->unique()->implode(', '),
                    'description' => $applied ? $description : null,
                    'allocated_amount' => (string) $allocation->allocated_amount,
                    'realized_at' => $allocation->realized_at?->toIso8601String(),
                    'status' => $allocation->status->value,
                    'status_label' => $statusLabel,
                    'applied' => $applied,
                    'payment_posted' => $posted,
                    'receipt_url' => "/api/v1/payments/{$allocation->payment_id}/receipt/export/print",
                ];
            });
    }

    private function canViewPayments(AgreementContext $context): bool
    {
        return $this->entitlements->featureEnabled($context->tenantId, TenantFeature::PAYMENT)
            && $this->access->can($context->actorId, $context->tenantId, PaymentPermission::PAYMENTS_VIEW);
    }

    private function documentBreakdown(Invoice $invoice, array $totals): array
    {
        $components = array_fill_keys([
            'base_rent_amount', 'driver_amount', 'excess_km_amount', 'overtime_amount',
            'night_out_amount', 'tolls_amount', 'additions_amount', 'reimbursement_amount',
        ], '0.000000');
        foreach ($invoice->lines as $line) {
            $key = $this->documentLineComponent($line);
            $base = $this->math->mul($line->quantity, $line->unit_price);
            $components[$key] = $this->math->add($components[$key], $base);
        }
        $ownerDeductions = $invoice->direction === InvoiceDirection::Inbound
            ? $invoice->adjustments->filter(fn (InvoiceAdjustment $row): bool => $row->effect === AdjustmentEffect::Decrease
                && $row->source_adjustment_type === OwnerSettlementBillingService::EXPENSE_DEDUCTION_SOURCE)
            : collect();

        return [
            ...$components,
            'deductions_amount' => $this->documentDeductions($invoice),
            'net_subtotal' => $totals['net_before_tax'],
            'tax_amount' => $totals['ordinary_tax'],
            'wht_withheld' => $this->math->sub('0', $totals['withholding']),
            'maintenance_deductions' => $this->math->sum($ownerDeductions->pluck('amount')),
            'grand_total' => (string) $invoice->grand_total,
            'paid_total' => (string) $invoice->paid_total,
        ];
    }

    private function documentDeductions(Invoice $invoice): string
    {
        $invoice->loadMissing(['lines', 'adjustments']);
        $deductions = $this->math->sum($invoice->lines->pluck('discount_amount'));
        foreach ($invoice->adjustments as $adjustment) {
            if (! in_array($adjustment->adjustment_type, [AdjustmentType::Withholding, AdjustmentType::Tax], true)
                && $adjustment->effect === AdjustmentEffect::Decrease) {
                $deductions = $this->math->add($deductions, (string) $adjustment->amount);
            }
        }

        return $deductions;
    }

    private function documentLineComponent(InvoiceLine $line): string
    {
        $category = $line->metadata['rental_category'] ?? null;
        $classified = match ($category) {
            'base' => 'base_rent_amount',
            'driver', BillingCycleItemCategory::DriverSalary->value, BillingCycleItemCategory::DriverAllowance->value => 'driver_amount',
            'mileage', BillingCycleItemCategory::ExcessKm->value => 'excess_km_amount',
            'normal', 'double', 'triple', BillingCycleItemCategory::Overtime->value => 'overtime_amount',
            'night', BillingCycleItemCategory::NightOut->value, BillingCycleItemCategory::NightOutAllowance->value => 'night_out_amount',
            'pooled_toll' => 'tolls_amount',
            'reimbursement' => 'reimbursement_amount',
            null, 'usage' => null,
            default => 'additions_amount',
        };
        if ($classified !== null) {
            return $classified;
        }

        $description = strtolower($line->description);

        return match (true) {
            in_array($line->source_line_type, [BaseChargeSource::Customer->value, BaseChargeSource::Owner->value], true),
            preg_match('/^(?:(?:stage [0-9]+|assessed|gross vehicle) )?(?:base rent|base lease rent|vehicle hire|lease rent)/', $description) === 1 => 'base_rent_amount',
            preg_match('/\b(?:excess mileage|excess km)\b/', $description) === 1 => 'excess_km_amount',
            preg_match('/\b(?:overtime|ot)\b/', $description) === 1 => 'overtime_amount',
            preg_match('/\bnight[- ]outs?\b/', $description) === 1 => 'night_out_amount',
            preg_match('/\bdriver (?:services|allowance|salary|rate)\b/', $description) === 1 => 'driver_amount',
            preg_match('/^(?:tolls?|highway)\b/', $description) === 1 => 'tolls_amount',
            default => 'additions_amount',
        };
    }

    private function documentTelematics(AgreementContext $context, Invoice $invoice): ?array
    {
        $customer = $invoice->direction === InvoiceDirection::Outbound;
        $chartTypes = $customer ? [RentalInvoiceQuery::CUSTOMER_CYCLE_CHART]
            : [RentalInvoiceQuery::OWNER_CYCLE_CHART, OwnerSettlementBillingService::CHART_SOURCE_TYPE];
        $sources = $invoice->sources->where('organization_unit_id', $context->organizationUnitId);
        $chartIds = $sources->whereIn('source_type', $chartTypes)->pluck('source_id')->unique();
        if ($chartIds->isNotEmpty()) {
            $charts = RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->with('vehicleUse.vehicle')
                ->whereKey($chartIds->all())->orderBy('id')->get();
            $vehicles = $charts->pluck('vehicleUse.vehicle');
        } else {
            // Older invoices did not store chart source IDs. A reopened cycle can have different charts.
            $source = $sources->first(fn ($row): bool => in_array($row->source_type, [
                'vehicle_rental_billing_cycle_supplementary', 'vehicle_rental_billing_cycle_consolidated',
                'vehicle_rental_billing_cycle_credit_note',
            ], true));
            $charts = $source === null ? collect() : BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where('status', BillingCycleStatus::Finalized)
                ->where($source->source_type === 'vehicle_rental_billing_cycle_consolidated'
                    ? 'final_invoice_id' : 'supplementary_invoice_id', $invoice->id)
                ->with('charts.vehicle')
                ->find($source->source_id)?->charts ?? collect();
            $vehicles = $charts->pluck('vehicle');
        }

        if ($charts->isEmpty()) {
            return null;
        }

        return [
            'has_charts' => true,
            'trips_count' => $charts->count(),
            'commercial_km' => $this->math->sum($charts->pluck('commercial_km')->map(fn ($km): string => (string) ($km ?? '0'))),
            'normal_ot_hours' => $this->math->div((string) $charts->sum('normal_ot_minutes'), '60', 2),
            'double_ot_hours' => $this->math->div((string) $charts->sum('double_ot_minutes'), '60', 2),
            'triple_ot_hours' => $this->math->div((string) $charts->sum('triple_ot_minutes'), '60', 2),
            'night_outs' => $charts->sum('night_outs'),
            'vehicles' => $vehicles->filter()->map(fn ($vehicle) => $vehicle->registration_number ?? $vehicle->vehicle_number)->filter()->unique()->values()->all(),
            'drivers' => $charts->pluck('driver_name_snapshot')->filter()->unique()->values()->all(),
        ];
    }

    public function updateDocument(AgreementContext $context, int $invoiceId, array $data): array
    {
        return DB::transaction(function () use ($context, $invoiceId, $data): array {
            $invoice = $this->baseRentalInvoiceQuery($context)
                ->lockForUpdate()
                ->findOrFail($invoiceId);

            $kind = $invoice->direction === InvoiceDirection::Outbound ? AgreementKind::Customer : AgreementKind::Owner;
            $this->authorization->assertBilling($context, $kind);
            $this->statusService->assertEditable($invoice);

            $expectedVersion = (int) ($data['expected_version'] ?? 0);
            if ($expectedVersion !== (int) $invoice->row_version) {
                throw new ConflictHttpException('Invoice was changed by another request. Reload it before performing this action.');
            }

            if (array_key_exists('due_date', $data)) {
                if ($data['due_date'] !== null && $invoice->invoice_date !== null && (string) $data['due_date'] < $invoice->invoice_date->toDateString()) {
                    throw ValidationException::withMessages(['due_date' => ['Due date must be on or after the invoice date.']]);
                }
                $invoice->due_date = $data['due_date'];
            }
            if (array_key_exists('notes', $data)) {
                $invoice->notes = $data['notes'];
            }

            $invoice->row_version += 1;
            $invoice->save();

            return $this->getDocumentDetail($context, $invoice->id);
        });
    }

    public function cancelDocument(AgreementContext $context, int $invoiceId, int $expectedVersion, string $reason): array
    {
        return DB::transaction(function () use ($context, $invoiceId, $expectedVersion, $reason): array {
            $invoice = $this->baseRentalInvoiceQuery($context)
                ->lockForUpdate()
                ->findOrFail($invoiceId);

            $kind = $invoice->direction === InvoiceDirection::Outbound ? AgreementKind::Customer : AgreementKind::Owner;
            $this->authorization->assertBilling($context, $kind);

            $this->statusService->transitionIfVersion(
                invoice: $invoice,
                to: InvoiceStatus::Cancelled,
                expectedVersion: $expectedVersion,
                actorId: $context->actorId,
                reason: $reason,
            );

            // A standalone base-rent or usage-charge document owns the charge created with it.
            // Sources adopted by a billing cycle or settlement have their own restoration workflows.
            $sources = $invoice->sources()->where('organization_unit_id', $context->organizationUnitId)->get();
            $source = $sources->count() === 1 ? $sources->first() : null;
            $baseSource = BaseChargeSource::forKind($kind)->value;
            $usageSource = UsageChargeSource::forKind($kind)->value;
            if ($source?->source_type === $baseSource) {
                $model = $kind === AgreementKind::Customer ? CustomerBaseCharge::class : OwnerBaseCharge::class;
                $charge = $model::query()->forContext($context->tenantId, $context->organizationUnitId)
                    ->whereNull('voided_at')
                    ->lockForUpdate()
                    ->find($source->source_id);
                if ($charge !== null) {
                    $this->chargeDocuments->void($charge, $baseSource, $context, [
                        'expected_charge_version' => $charge->row_version,
                        'reason' => $reason,
                    ]);
                }
            } elseif ($source?->source_type === $usageSource) {
                $model = $kind === AgreementKind::Customer ? CustomerUsageCharge::class : OwnerUsageCharge::class;
                $charge = $model::query()->forContext($context->tenantId, $context->organizationUnitId)
                    ->whereNull('voided_at')
                    ->lockForUpdate()
                    ->find($source->source_id);
                if ($charge !== null) {
                    $this->mileage->assertReversible($kind, $context, $charge);
                    $this->chargeDocuments->void($charge, $usageSource, $context, [
                        'expected_charge_version' => $charge->row_version,
                        'reason' => $reason,
                    ]);
                }
            }

            return $this->getDocumentDetail($context, $invoice->id);
        });
    }

    /** @return list<string> */
    private function visibleDirections(AgreementContext $context, ?string $direction = null): array
    {
        if ($direction !== null && $direction !== '') {
            $this->authorization->assert($context, $direction === InvoiceDirection::Outbound->value ? AgreementKind::Customer : AgreementKind::Owner, false);

            return [$direction];
        }

        $visible = [];
        foreach ([InvoiceDirection::Outbound->value => AgreementKind::Customer, InvoiceDirection::Inbound->value => AgreementKind::Owner] as $value => $kind) {
            try {
                $this->authorization->assert($context, $kind, false);
                $visible[] = $value;
            } catch (AuthorizationException) {
                continue;
            }
        }

        if ($visible === []) {
            throw new AuthorizationException('This Rental action requires permission to view customer or owner agreements.');
        }

        return $visible;
    }

    private function formatDocumentItem(Invoice $invoice, ?array $context, string $today): array
    {
        $balanceDue = $this->settlement->remaining($invoice);
        $paidTotal = (string) ($invoice->balance?->paid_amount ?? $invoice->paid_total ?? '0.000000');
        $grandTotal = (string) $invoice->grand_total;

        $status = $invoice->status instanceof InvoiceStatus ? $invoice->status : InvoiceStatus::from((string) $invoice->status);
        $balanceStatus = $this->settlement->status($invoice, $today);
        $direction = $invoice->direction instanceof InvoiceDirection ? $invoice->direction : InvoiceDirection::from((string) $invoice->direction);

        $whtAmount = $this->financialPresentation->withholdingDeducted($invoice);
        $maintenanceAmount = '0.000000';
        foreach ($invoice->adjustments as $adj) {
            if ($adj->source_adjustment_type === OwnerSettlementBillingService::EXPENSE_DEDUCTION_SOURCE
                && $adj->effect === AdjustmentEffect::Decrease) {
                $maintenanceAmount = $this->math->add($maintenanceAmount, (string) $adj->amount);
            }
        }

        $deductionsTotal = $this->documentDeductions($invoice);
        $grossAmount = $direction === InvoiceDirection::Inbound
            ? $this->math->sum([$grandTotal, $whtAmount, $deductionsTotal])
            : $this->math->sum([(string) $invoice->subtotal, (string) $invoice->tax_total, (string) $invoice->charge_total]);

        $partyName = '-';
        $partyCode = '-';
        $partyPhone = null;
        if ($direction === InvoiceDirection::Outbound && $invoice->customer) {
            $partyName = $invoice->customer->name;
            $partyCode = $invoice->customer->code ?? $invoice->customer->customer_number ?? '-';
            $partyPhone = $invoice->customer->phone ?? $invoice->customer->mobile;
        } elseif ($direction === InvoiceDirection::Inbound && $invoice->supplier) {
            $partyName = $invoice->supplier->name;
            $partyCode = $invoice->supplier->code ?? $invoice->supplier->supplier_number ?? '-';
            $partyPhone = $invoice->supplier->phone ?? $invoice->supplier->mobile;
        }

        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'invoice_type' => $invoice->invoice_type instanceof InvoiceType ? $invoice->invoice_type->value : (string) $invoice->invoice_type,
            'direction' => $direction->value,
            'status' => $status->value,
            'balance_status' => $balanceStatus->value,
            'balance_status_label' => $this->settlement->label($invoice, $balanceStatus),
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'currency' => [
                'id' => $invoice->currency_id,
                'code' => $invoice->currency_code_snapshot ?? $invoice->currency?->code ?? '',
                'symbol' => $invoice->currency?->symbol ?? '',
                'decimal_places' => $invoice->currency?->decimal_places,
            ],
            'subtotal' => (string) $invoice->subtotal,
            'tax_total' => (string) $invoice->tax_total,
            'discount_total' => (string) $invoice->discount_total,
            'charge_total' => (string) $invoice->charge_total,
            'adjustment_total' => (string) $invoice->adjustment_total,
            'grand_total' => $grandTotal,
            'paid_total' => $paidTotal,
            'credit_total' => (string) ($invoice->balance?->credit_allocated_amount ?? $invoice->credit_total ?? '0.000000'),
            'balance_due' => $balanceDue,
            'wht_amount' => $whtAmount,
            'deductions_total' => $deductionsTotal,
            'maintenance_deductions' => $maintenanceAmount,
            'gross_amount' => $grossAmount,
            'notes' => $invoice->notes,
            'party' => [
                'id' => $invoice->party_id,
                'type' => $invoice->party_type,
                'name' => $invoice->party_name_snapshot ?: $partyName,
                'code' => $invoice->party_code_snapshot ?: $partyCode,
                'phone' => $invoice->party_phone_snapshot ?: $partyPhone,
            ],
            'agreement' => $context['agreement'] ?? null,
            'vehicle' => $context['vehicle'] ?? null,
            'driver_name' => $context['driver_name'] ?? null,
            'row_version' => (int) $invoice->row_version,
            'created_at' => $invoice->created_at?->toIso8601String(),
        ];
    }

    /**
     * Bulk resolves agreement, vehicle, and driver details for invoices without N+1 queries.
     *
     * @param  Collection<int, Invoice>  $invoices
     * @return array<int, array{agreement: ?array, vehicle: ?array, driver_name: ?string}>
     */
    public function bulkLoadRentalContexts(AgreementContext $context, Collection $invoices): array
    {
        if ($invoices->isEmpty()) {
            return [];
        }

        $invoiceIds = $invoices->pluck('id')->all();

        // 1. Direct billing cycles linked to these invoices
        $billingCycles = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where(function (Builder $b) use ($invoiceIds): void {
                $b->whereIn('initial_invoice_id', $invoiceIds)
                    ->orWhereIn('supplementary_invoice_id', $invoiceIds)
                    ->orWhereIn('final_invoice_id', $invoiceIds);
            })
            ->with([
                'customerAgreement.party',
                'customerAgreement.vehicleUses.vehicle.make',
                'customerAgreement.vehicleUses.vehicle.model',
                'ownerAgreement.party',
                'ownerAgreement.vehicle',
                'ownerAgreement.vehicleUses.vehicle.make',
                'ownerAgreement.vehicleUses.vehicle.model',
                'items.vehicle.make',
                'items.vehicle.model',
                'items.driver',
                'charts.vehicle',
                'charts.runningChart',
            ])
            ->get();

        $invoiceToCycles = [];
        foreach ($billingCycles->sortBy('id') as $cycle) {
            foreach (array_unique(array_filter([$cycle->initial_invoice_id, $cycle->supplementary_invoice_id, $cycle->final_invoice_id])) as $id) {
                $invoiceToCycles[$id][] = $cycle;
            }
        }

        // 2. Sources linked to cycles or agreements
        $cycleIds = [];
        $ownerAgreementIds = [];
        $customerBaseChargeIds = [];
        $ownerBaseChargeIds = [];
        $customerUsageChargeIds = [];
        $ownerUsageChargeIds = [];
        $agreementReferences = [];
        $adjustmentIds = [];
        $recoveryIds = [];
        $ownerAllocationIds = [];
        $sourcesByInvoice = $invoices->mapWithKeys(fn (Invoice $invoice) => [
            $invoice->id => $invoice->sources->where('organization_unit_id', $context->organizationUnitId),
        ]);

        foreach ($sourcesByInvoice as $sources) {
            foreach ($sources as $source) {
                $st = (string) $source->source_type;
                $sid = (int) $source->source_id;
                if (in_array($st, RentalInvoiceQuery::CYCLE_SOURCES, true)) {
                    $cycleIds[] = $sid;
                } elseif ($st === OwnerSettlementBillingService::SOURCE_TYPE) {
                    $ownerAgreementIds[] = $sid;
                } elseif ($st === BaseChargeSource::Customer->value) {
                    $customerBaseChargeIds[] = $sid;
                } elseif ($st === BaseChargeSource::Owner->value) {
                    $ownerBaseChargeIds[] = $sid;
                } elseif ($st === UsageChargeSource::Customer->value) {
                    $customerUsageChargeIds[] = $sid;
                } elseif ($st === UsageChargeSource::Owner->value) {
                    $ownerUsageChargeIds[] = $sid;
                } elseif ($st === RentalInvoiceQuery::ADJUSTMENT) {
                    $adjustmentIds[] = $sid;
                } elseif ($st === RentalInvoiceQuery::CUSTOMER_RECOVERY) {
                    $recoveryIds[] = $sid;
                } elseif (in_array($st, [
                    OwnerSettlementBillingService::EXPENSE_DEDUCTION_SOURCE,
                    OwnerSettlementBillingService::EXPENSE_REIMBURSEMENT_SOURCE,
                ], true)) {
                    $ownerAllocationIds[] = $sid;
                }

                if ($source->source_document_number && RentalInvoiceQuery::isLegacyAgreementSource($st)) {
                    $agreementReferences[] = $source->source_document_number;
                }
            }
        }

        if (! empty($cycleIds)) {
            $extraCycles = BillingCycle::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', array_unique($cycleIds))
                ->with([
                    'customerAgreement.party',
                    'customerAgreement.vehicleUses.vehicle.make',
                    'customerAgreement.vehicleUses.vehicle.model',
                    'ownerAgreement.party',
                    'ownerAgreement.vehicle',
                    'ownerAgreement.vehicleUses.vehicle.make',
                    'ownerAgreement.vehicleUses.vehicle.model',
                    'items.vehicle.make',
                    'items.vehicle.model',
                    'items.driver',
                    'charts.vehicle',
                    'charts.runningChart',
                ])
                ->get()
                ->keyBy('id');
        } else {
            $extraCycles = collect();
        }

        $chargeAgreements = [
            BaseChargeSource::Customer->value => CustomerBaseCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', $customerBaseChargeIds)->pluck('agreement_id', 'id'),
            UsageChargeSource::Customer->value => CustomerUsageCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', $customerUsageChargeIds)->pluck('agreement_id', 'id'),
            BaseChargeSource::Owner->value => OwnerBaseCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', $ownerBaseChargeIds)->pluck('agreement_id', 'id'),
            UsageChargeSource::Owner->value => OwnerUsageCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereIn('id', $ownerUsageChargeIds)->pluck('agreement_id', 'id'),
        ];
        $adjustments = AgreementAdjustment::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereKey($adjustmentIds)->get()->keyBy('id');
        $recoveries = RentalExpenseAllocation::query()
            ->where('tenant_id', $context->tenantId)->where('organization_unit_id', $context->organizationUnitId)
            ->whereKey(array_unique(array_merge($recoveryIds, $ownerAllocationIds)))->with('expense.vehicle')->get()->keyBy('id');
        $customerUsageVehicles = CustomerUsageCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereKey($customerUsageChargeIds)->pluck('running_chart_id', 'id');
        $usageCharts = RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereKey($customerUsageVehicles->filter()->all())->with('vehicleUse.vehicle')->get()->keyBy('id');
        $allCustomerAgrIds = $chargeAgreements[BaseChargeSource::Customer->value]
            ->concat($chargeAgreements[UsageChargeSource::Customer->value])
            ->concat($adjustments->pluck('customer_agreement_id'))->concat($recoveries->pluck('target_customer_agreement_id'))->filter()->unique()->all();
        $allOwnerAgrIds = $chargeAgreements[BaseChargeSource::Owner->value]
            ->concat($chargeAgreements[UsageChargeSource::Owner->value])->concat($ownerAgreementIds)
            ->concat($adjustments->pluck('owner_agreement_id'))
            ->concat($recoveries->whereIn('id', $ownerAllocationIds)->pluck('target_owner_agreement_id'))
            ->filter()->unique()->all();
        $allAgreementRefs = array_unique(array_filter($agreementReferences));

        $customerAgreements = (! empty($allCustomerAgrIds) || ! empty($allAgreementRefs))
            ? CustomerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where(function (Builder $b) use ($allCustomerAgrIds, $allAgreementRefs): void {
                    if (! empty($allCustomerAgrIds)) {
                        $b->whereIn('id', $allCustomerAgrIds);
                    }
                    if (! empty($allAgreementRefs)) {
                        $b->orWhereIn('reference', $allAgreementRefs);
                    }
                })
                ->with(['party', 'vehicleUses.vehicle.make', 'vehicleUses.vehicle.model'])
                ->get()
            : collect();

        $ownerAgreements = (! empty($allOwnerAgrIds) || ! empty($allAgreementRefs))
            ? OwnerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->where(function (Builder $b) use ($allOwnerAgrIds, $allAgreementRefs): void {
                    if (! empty($allOwnerAgrIds)) {
                        $b->whereIn('id', $allOwnerAgrIds);
                    }
                    if (! empty($allAgreementRefs)) {
                        $b->orWhereIn('reference', $allAgreementRefs);
                    }
                })
                ->with(['party', 'vehicle.make', 'vehicle.model', 'vehicleUses.vehicle.make', 'vehicleUses.vehicle.model'])
                ->get()
            : collect();

        $custAgrById = $customerAgreements->keyBy('id');
        $custAgrByRef = $customerAgreements->keyBy('reference');
        $ownAgrById = $ownerAgreements->keyBy('id');
        $ownAgrByRef = $ownerAgreements->keyBy('reference');

        $result = [];
        foreach ($invoices as $inv) {
            $sources = $sourcesByInvoice[$inv->id];
            $veh = null;
            $drvName = null;
            $kind = $inv->direction === InvoiceDirection::Outbound ? 'customer' : 'owner';
            $expectedPartyType = $kind === 'customer' ? InvoicePartyType::Customer : InvoicePartyType::Supplier;
            if ($inv->party_type !== $expectedPartyType->value) {
                continue;
            }

            $hasDirectCycle = isset($invoiceToCycles[$inv->id]);
            $candidateCycles = $invoiceToCycles[$inv->id] ?? $sources->whereIn('source_type', RentalInvoiceQuery::CYCLE_SOURCES)
                ->map(fn ($source) => $extraCycles->get($source->source_id))->filter()->sortBy('id')->all();
            $typedAgreements = [];
            $legacyAgreements = [];
            $cyclesByAgreement = [];
            foreach ($candidateCycles as $candidateCycle) {
                $candidate = $kind === 'customer' ? $candidateCycle->customerAgreement : $candidateCycle->ownerAgreement;
                if ($candidate !== null && (int) $candidate->party?->id === (int) $inv->party_id) {
                    $typedAgreements[$candidate->id] = $candidate;
                    $cyclesByAgreement[$candidate->id] ??= $candidateCycle;
                }
            }
            if (! $hasDirectCycle) {
                foreach ($sources as $source) {
                    $st = (string) $source->source_type;
                    $sid = (int) $source->source_id;
                    $legacy = RentalInvoiceQuery::isLegacyAgreementSource($st);
                    $candidate = match ($st) {
                        OwnerSettlementBillingService::SOURCE_TYPE => $ownAgrById->get($sid),
                        BaseChargeSource::Customer->value, UsageChargeSource::Customer->value => $custAgrById->get($chargeAgreements[$st]->get($sid)),
                        BaseChargeSource::Owner->value, UsageChargeSource::Owner->value => $ownAgrById->get($chargeAgreements[$st]->get($sid)),
                        RentalInvoiceQuery::ADJUSTMENT => $kind === 'customer'
                            ? $custAgrById->get($adjustments->get($sid)?->customer_agreement_id)
                            : $ownAgrById->get($adjustments->get($sid)?->owner_agreement_id),
                        RentalInvoiceQuery::CUSTOMER_RECOVERY => $custAgrById->get($recoveries->get($sid)?->target_customer_agreement_id),
                        OwnerSettlementBillingService::EXPENSE_DEDUCTION_SOURCE,
                        OwnerSettlementBillingService::EXPENSE_REIMBURSEMENT_SOURCE => $ownAgrById->get($recoveries->get($sid)?->target_owner_agreement_id),
                        default => null,
                    };
                    if ($legacy && $source->source_document_number) {
                        $candidate = $kind === 'customer'
                            ? $custAgrByRef->get($source->source_document_number)
                            : $ownAgrByRef->get($source->source_document_number);
                    }

                    if ($candidate !== null && ($candidate instanceof CustomerAgreement) === ($kind === 'customer')
                        && (int) $candidate->party?->id === (int) $inv->party_id) {
                        if ($legacy) {
                            $legacyAgreements[$candidate->id] = $candidate;
                        } else {
                            $typedAgreements[$candidate->id] = $candidate;
                        }
                    }
                }
            }

            $hasTypedEvidence = $hasDirectCycle || $sources->contains(fn ($source) => RentalInvoiceQuery::isTypedAgreementSource($source->source_type));
            $matches = $hasTypedEvidence ? $typedAgreements : $legacyAgreements;
            $agr = count($matches) === 1 ? reset($matches) : null;
            $cycle = $agr === null ? null : ($cyclesByAgreement[$agr->id] ?? null);
            if ($cycle !== null) {
                $firstItem = $cycle->items->first();
                $veh = $firstItem?->vehicle ?? $cycle->charts->first()?->vehicle;
                $driver = $firstItem?->driver;
                $drvName = $driver === null ? null : ($driver->display_name ?? trim($driver->first_name.' '.$driver->last_name));
                if (empty($drvName)) {
                    $chartDrivers = $cycle->charts->pluck('runningChart.driver_name_snapshot')->filter()->unique();
                    $drvName = $chartDrivers->isEmpty() ? null : $chartDrivers->join(', ');
                }
            }

            // Fallback vehicle from agreement vehicle or vehicle uses
            if ($veh === null && $agr !== null) {
                if ($agr instanceof OwnerAgreement && $agr->relationLoaded('vehicle') && $agr->vehicle !== null) {
                    $veh = $agr->vehicle;
                } elseif ($agr->relationLoaded('vehicleUses')) {
                    $veh = $agr->vehicleUses->first()?->vehicle;
                }
            }

            $reportVehicle = null;
            if ($agr instanceof OwnerAgreement) {
                $reportVehicle = $agr->vehicle;
            } elseif ($agr instanceof CustomerAgreement) {
                $explicitVehicles = collect();
                if ($cycle !== null && $cycle->customer_agreement_id === $agr->id) {
                    $explicitVehicles = $cycle->items->pluck('vehicle')->concat($cycle->charts->pluck('vehicle'));
                }
                foreach ($sources as $source) {
                    if ($source->source_type === UsageChargeSource::Customer->value
                        && (int) $chargeAgreements[$source->source_type]->get($source->source_id) === $agr->id) {
                        $explicitVehicles->push($usageCharts->get($customerUsageVehicles->get($source->source_id))?->vehicleUse?->vehicle);
                    } elseif ($source->source_type === RentalInvoiceQuery::CUSTOMER_RECOVERY) {
                        $recovery = $recoveries->get($source->source_id);
                        if ($recovery?->target_customer_agreement_id === $agr->id) {
                            $explicitVehicles->push($recovery->expense?->vehicle);
                        }
                    }
                }
                $explicitVehicles = $explicitVehicles->filter()->unique('id')->values();
                $candidates = $explicitVehicles;
                if ($candidates->isEmpty() || $cycle !== null) {
                    $snapshot = $inv->relationLoaded('documentSnapshot') ? $inv->documentSnapshot : null;
                    $from = $snapshot?->supply_period_start ?? $cycle?->period_from;
                    $until = $snapshot?->supply_period_end ?? $cycle?->period_until;
                    $timezone = $this->calendar->timezone($context);
                    $start = $from === null ? null : CarbonImmutable::parse($from->toDateString(), $timezone);
                    $end = $until === null ? null : CarbonImmutable::parse($until->toDateString(), $timezone)->addDay();
                    $custodyVehicles = $agr->vehicleUses->filter(fn ($use) => $use->handed_over_at !== null
                        && ($end === null || $use->handed_over_at < $end)
                        && ($start === null || $use->returned_at === null || $use->returned_at > $start))
                        ->pluck('vehicle')->filter();
                    $candidates = $candidates->concat($custodyVehicles)->unique('id')->values();
                }
                if ($candidates->count() === 1) {
                    $reportVehicle = $candidates->first();
                }
            }

            $sourceDocNum = $hasTypedEvidence || count($matches) > 1 ? null : $sources->first()?->source_document_number;

            $result[$inv->id] = [
                'agreement' => $agr !== null ? [
                    'id' => $agr->id,
                    'currency_id' => $agr->currency_id,
                    'reference' => $agr->reference,
                    'party_name' => $agr->party_name_snapshot,
                    'party_code' => $agr->party_code_snapshot,
                    'kind' => $agr instanceof CustomerAgreement ? 'customer' : 'owner',
                    'status' => $agr->status?->value ?? (string) $agr->status,
                    'starts_on' => $agr->starts_on?->format('Y-m-d'),
                    'ends_on' => $agr->ends_on?->format('Y-m-d'),
                ] : ($sourceDocNum ? [
                    'id' => null,
                    'reference' => $sourceDocNum,
                    'kind' => $kind,
                    'status' => null,
                    'starts_on' => null,
                    'ends_on' => null,
                ] : null),
                'vehicle' => $veh !== null ? [
                    'id' => $veh->id,
                    'registration_number' => $veh->registration_number,
                    'make_model' => trim(($veh->make?->name ?? '').' '.($veh->model?->name ?? '')),
                ] : null,
                'report_vehicle' => $reportVehicle === null ? null : [
                    'id' => $reportVehicle->id,
                    'registration_number' => ($agr instanceof OwnerAgreement ? ($agr->vehicle_registration_snapshot ?: $agr->vehicle_number_snapshot) : null)
                        ?: ($reportVehicle->registration_number ?: $reportVehicle->vehicle_number),
                ],
                'driver_name' => $drvName,
            ];
        }

        return $result;
    }

    public function previewQuotation(AgreementContext $context, array $input): array
    {
        $this->authorization->assertBilling($context, AgreementKind::Customer);

        if (! empty($input['billing_cycle_id'])) {
            $cycle = BillingCycle::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereNotNull('customer_agreement_id')
                ->where('status', '!=', BillingCycleStatus::Cancelled)
                ->findOrFail((int) $input['billing_cycle_id'], ['id']);

            return $this->invoicingService->previewQuotationDocument($context, $cycle->id);
        }

        $agreementId = (int) ($input['customer_agreement_id'] ?? $input['agreement_id'] ?? 0);
        if ($agreementId <= 0) {
            throw ValidationException::withMessages(['agreement' => ['Specify either a billing cycle ID or a customer agreement ID.']]);
        }

        $periodFrom = $input['period_from'] ?? null;
        $periodUntil = $input['period_until'] ?? null;

        $agreement = CustomerAgreement::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->with(['party', 'vehicleUses.vehicle.make', 'vehicleUses.vehicle.model'])
            ->findOrFail($agreementId);

        $today = $this->calendar->today($context);
        $fromStr = (string) ($periodFrom ?? $agreement->starts_on?->toDateString() ?? $today->startOfMonth()->toDateString());
        $untilStr = (string) ($periodUntil ?? $today->toDateString());
        if ($untilStr < $fromStr) {
            throw ValidationException::withMessages(['period_until' => ['The quotation end date must be on or after its start date.']]);
        }
        $fromDate = CarbonImmutable::parse($fromStr, $this->calendar->timezone($context));
        $untilDate = CarbonImmutable::parse($untilStr, $this->calendar->timezone($context));

        $isDaily = $agreement->basis === RentalBasis::Daily;
        $legacyRate = $agreement->terms[$isDaily ? 'daily_rate' : 'base_monthly_rate'] ?? '0.000000';
        $baseRate = (string) ($input['base_rent_amount'] ?? $agreement->terms['base_rate'] ?? $legacyRate);
        $daysInPeriod = (int) $fromDate->diffInDays($untilDate) + 1;

        $custodyDays = isset($input['custody_days']) && is_numeric($input['custody_days'])
            ? (int) $input['custody_days']
            : $daysInPeriod;
        if ($custodyDays > $daysInPeriod) {
            throw ValidationException::withMessages(['custody_days' => ['Custody days cannot exceed the selected period.']]);
        }

        $baseRent = $baseRate;
        if ($isDaily) {
            $baseRent = $this->math->mul($baseRate, $custodyDays);
        } elseif (! isset($input['base_rent_amount']) && isset($agreement->terms['base_rate'])) {
            $baseRent = $this->baseRentPreview->calculate(AgreementKind::Customer, $context, $agreement->id, [
                'policy' => BaseRentPolicy::ActualCalendarDays->value,
                'expected_version' => $agreement->row_version,
                'from' => $fromStr,
                'until' => $untilStr,
            ])['base_rent'];
        }
        if (! $isDaily && $custodyDays < $daysInPeriod) {
            $baseRent = $this->math->div($this->math->mul($baseRent, $custodyDays), $daysInPeriod);
        }

        $driverRate = (string) ($input['driver_rate'] ?? $agreement->terms['driver_rate'] ?? '0');
        $driver = $this->driverPricing->forPeriod($agreement, $fromDate, $untilDate, $driverRate);
        $driverAmount = $driver['amount'];
        $driverFormula = $driver['formula'];
        if ($custodyDays < $daysInPeriod && $this->math->isPositive($driverAmount)) {
            $driverAmount = $this->math->div($this->math->mul($driverAmount, $custodyDays), $daysInPeriod);
            $driverFormula = '('.$driverFormula.") × {$custodyDays}/{$daysInPeriod} custody days";
        }

        $periodStartInstant = $fromDate->startOfDay()->utc()->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
        $periodEndInstant = $untilDate->addDay()->startOfDay()->utc()->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
        $periodUses = $agreement->vehicleUses
            ->filter(function ($use) use ($periodStartInstant, $periodEndInstant): bool {
                if (($use->status?->value ?? (string) $use->status) === VehicleUseStatus::Cancelled->value) {
                    return false;
                }
                $startsAt = $use->starts_at?->utc()->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
                $endsAt = ($use->returned_at ?? $use->ends_at)?->utc()->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);

                return ($startsAt === null || $startsAt < $periodEndInstant)
                    && ($endsAt === null || $endsAt >= $periodStartInstant);
            })
            ->values();
        $custodyUses = $periodUses->isNotEmpty()
            ? $periodUses
            : $agreement->vehicleUses->reject(fn ($use): bool => ($use->status?->value ?? (string) $use->status) === VehicleUseStatus::Cancelled->value)->values();

        $custodyVehicles = $custodyUses->map(fn ($use) => $use->vehicle)->filter()->unique('id')->values();
        $vehicle = $custodyVehicles->first();
        $custodyVehicleNumbers = $custodyVehicles
            ->map(fn ($v) => $v->registration_number ?? $v->vehicle_number)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $vehicleNo = $custodyVehicleNumbers !== [] ? implode(', ', $custodyVehicleNumbers) : 'Fleet Vehicle';
        $vehicleMakeModel = trim(($vehicle?->make?->name ?? '').' '.($vehicle?->model?->name ?? ''));

        $lines = [];
        $lineNum = 1;
        if ($this->math->isPositive($baseRent)) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => "Base Rental Fee · {$vehicleNo} · {$custodyDays}/{$daysInPeriod} Custody Days ({$fromStr} To {$untilStr})",
                'quantity' => $isDaily ? (string) $custodyDays : '1.000000',
                'unit' => $isDaily ? 'days' : null,
                'unit_price' => $isDaily ? $baseRate : $baseRent,
                'discount_amount' => '0.000000',
                'tax_amount' => '0.000000',
                'line_total' => $baseRent,
            ];
        }

        $periodStart = $periodStartInstant;
        $periodEnd = $periodEndInstant;

        $finalizedCycleChartIds = BillingCycleChart::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->whereHas('billingCycle', fn (Builder $q) => $q
                ->where('customer_agreement_id', $agreement->id)
                ->where('status', BillingCycleStatus::Finalized))
            ->select('running_chart_id');

        $usageCharges = CustomerUsageCharge::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('agreement_id', $agreement->id)
            ->whereNull('voided_at')
            ->whereNotNull('running_chart_id')
            ->get(['id', 'running_chart_id']);
        $billedUsageChargeIds = $usageCharges->isEmpty() ? [] : $this->chargeDocuments->liveChargeIds(
            $context,
            UsageChargeSource::Customer->value,
            $usageCharges->modelKeys(),
        );
        $billedUsageChartIds = $usageCharges->whereIn('id', $billedUsageChargeIds)->pluck('running_chart_id')->all();

        $charts = RunningChart::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->whereHas('vehicleUse', fn ($q) => $q->where('customer_agreement_id', $agreement->id))
            ->whereIn('entry_type', [RunningChartEntryType::Customer->value, RunningChartEntryType::Combined->value])
            ->where('status', RunningChartStatus::Finalized)
            ->where('starts_at', '>=', $periodStart)
            ->where('ends_at', '<=', $periodEnd)
            ->whereNotIn('id', $finalizedCycleChartIds)
            ->when($billedUsageChartIds !== [], fn (Builder $q) => $q->whereNotIn('id', $billedUsageChartIds))
            ->with(['vehicleUse.vehicle.make', 'vehicleUse.vehicle.model'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        $chartIds = $charts->pluck('id')->all();

        $commercialKm = '0.000000';
        $normalOt = 0;
        $doubleOt = 0;
        $tripleOt = 0;
        $nightOuts = 0;
        foreach ($charts as $c) {
            $commercialKm = $this->math->add($commercialKm, (string) ($c->commercial_km ?? 0), 6);
            $normalOt += (int) ($c->normal_ot_minutes ?? 0);
            $doubleOt += (int) ($c->double_ot_minutes ?? 0);
            $tripleOt += (int) ($c->triple_ot_minutes ?? 0);
            $nightOuts += (int) ($c->night_outs ?? 0);
        }

        $freeKm = (string) ($agreement->terms['included_km'] ?? $agreement->terms['free_km_allowance'] ?? '0.000000');
        $excessRate = (string) ($input['excess_km_rate'] ?? $agreement->terms['excess_km_rate'] ?? '0.000000');
        $excessKm = isset($input['excess_km']) && is_numeric($input['excess_km'])
            ? (string) $input['excess_km']
            : ($this->math->compare($commercialKm, $freeKm) > 0 ? $this->math->sub($commercialKm, $freeKm, 6) : '0.000000');
        $excessKmAmount = $this->math->mul($excessKm, $excessRate, 6);

        $normalOtRate = (string) ($input['normal_ot_rate'] ?? $agreement->terms['normal_ot_rate'] ?? '0.000000');
        $doubleOtRate = (string) ($input['double_ot_rate'] ?? $agreement->terms['double_ot_rate'] ?? '0.000000');
        $tripleOtRate = (string) ($input['triple_ot_rate'] ?? $agreement->terms['triple_ot_rate'] ?? '0.000000');
        $nightOutRate = (string) ($input['night_out_rate'] ?? $agreement->terms['night_out_rate'] ?? '0.000000');

        $normalOtHours = isset($input['normal_ot_hours']) && is_numeric($input['normal_ot_hours'])
            ? (string) $input['normal_ot_hours']
            : $this->math->div((string) $normalOt, '60', 6);
        $doubleOtHours = isset($input['double_ot_hours']) && is_numeric($input['double_ot_hours'])
            ? (string) $input['double_ot_hours']
            : $this->math->div((string) $doubleOt, '60', 6);
        $tripleOtHours = isset($input['triple_ot_hours']) && is_numeric($input['triple_ot_hours'])
            ? (string) $input['triple_ot_hours']
            : $this->math->div((string) $tripleOt, '60', 6);

        $normalAmt = isset($input['normal_ot_hours']) ? $this->math->mul($normalOtHours, $normalOtRate)
            : $this->math->div($this->math->mul((string) $normalOt, $normalOtRate), '60');
        $doubleAmt = isset($input['double_ot_hours']) ? $this->math->mul($doubleOtHours, $doubleOtRate)
            : $this->math->div($this->math->mul((string) $doubleOt, $doubleOtRate), '60');
        $tripleAmt = isset($input['triple_ot_hours']) ? $this->math->mul($tripleOtHours, $tripleOtRate)
            : $this->math->div($this->math->mul((string) $tripleOt, $tripleOtRate), '60');
        $overtimeAmount = $this->math->add($normalAmt, $this->math->add($doubleAmt, $tripleAmt, 6), 6);

        $nightOutsCount = isset($input['night_outs']) && is_numeric($input['night_outs'])
            ? (int) $input['night_outs']
            : $nightOuts;
        $nightOutAmount = $this->math->mul((string) $nightOutsCount, $nightOutRate, 6);

        $tollsAmount = isset($input['tolls_amount']) && is_numeric($input['tolls_amount'])
            ? (string) $input['tolls_amount']
            : '0.000000';

        if ($this->math->compare($driverAmount, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => 'Driver services and allowance · '.$driverFormula,
                'quantity' => $isDaily ? (string) $custodyDays : '1.000000',
                'unit' => $isDaily ? 'days' : null,
                'unit_price' => $isDaily ? $driverRate : $driverAmount,
                'discount_amount' => '0.000000',
                'tax_amount' => '0.000000',
                'line_total' => $driverAmount,
            ];
        }

        if ($this->math->compare($excessKmAmount, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => "Excess Mileage Charge · {$excessKm} km @ {$excessRate}/km",
                'quantity' => $excessKm,
                'unit' => 'km',
                'unit_price' => $excessRate,
                'discount_amount' => '0.000000',
                'tax_amount' => '0.000000',
                'line_total' => $excessKmAmount,
            ];
        }

        foreach ([
            'Normal' => [$normalOtHours, $normalOtRate, $normalAmt, $normalOt, 'normal_ot_hours'],
            'Double' => [$doubleOtHours, $doubleOtRate, $doubleAmt, $doubleOt, 'double_ot_hours'],
            'Triple' => [$tripleOtHours, $tripleOtRate, $tripleAmt, $tripleOt, 'triple_ot_hours'],
        ] as $tier => [$hours, $rate, $amount, $minutes, $field]) {
            if (! $this->math->isPositive($amount)) {
                continue;
            }
            $extends = $this->math->compare($this->math->mul($hours, $rate), $amount) === 0;
            $measure = isset($input[$field]) || $extends ? "{$hours} hrs" : "{$minutes} min";
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => "Driver Overtime · {$tier} · {$measure} @ {$rate}/hr",
                'quantity' => $extends ? $hours : '1.000000',
                'unit' => $extends ? 'hrs' : null,
                'unit_price' => $extends ? $rate : $amount,
                'discount_amount' => '0.000000',
                'tax_amount' => '0.000000',
                'line_total' => $amount,
            ];
        }

        if ($this->math->compare($nightOutAmount, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => "Driver Night-Out Allowance · {$nightOutsCount} Nights @ {$nightOutRate}",
                'quantity' => (string) $nightOutsCount,
                'unit' => 'nights',
                'unit_price' => $nightOutRate,
                'discount_amount' => '0.000000',
                'tax_amount' => '0.000000',
                'line_total' => $nightOutAmount,
            ];
        }

        if ($this->math->compare($tollsAmount, '0.000000') > 0) {
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => 'Expressway Tolls & Parking Charges',
                'quantity' => '1.000000',
                'unit' => null,
                'unit_price' => $tollsAmount,
                'discount_amount' => '0.000000',
                'tax_amount' => '0.000000',
                'line_total' => $tollsAmount,
            ];
        }

        // Additions (AC differentials, confirmed customer recoveries, pending authorized debit adjustments, manual inputs)
        $additionsAmount = '0.000000';
        foreach ($charts as $chart) {
            $charge = $this->airConditioningPricing->forChart($chart, $agreement->terms ?? []);
            if ($charge === null) {
                continue;
            }
            $additionsAmount = $this->math->add($additionsAmount, $charge['amount']);
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => $charge['label'].' · '.$charge['formula'],
                'quantity' => $charge['distance'],
                'unit' => 'km',
                'unit_price' => $charge['rate'],
                'discount_amount' => '0.000000',
                'tax_amount' => '0.000000',
                'line_total' => $charge['amount'],
            ];
        }

        $cutoff = min($untilStr, $today->toDateString());
        $nextCutoff = CarbonImmutable::parse($cutoff)->addDay()->toDateString();
        $recoveries = RentalExpenseAllocation::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('target_customer_agreement_id', $agreement->id)
            ->where('allocation_type', RentalExpenseAllocationType::CustomerRecovery)
            ->where('status', RentalExpenseAllocationStatus::Confirmed->value)
            ->whereNull('invoice_id')
            ->where('net_amount', '>', '0')
            ->where('withholding_amount', '0')
            ->whereHas('expense', fn (Builder $query) => $query
                ->where('organization_unit_id', $context->organizationUnitId)
                ->where('status', RentalExpenseStatus::Allocated)
                ->where('currency_id', $agreement->currency_id)
                ->where(function (Builder $scope) use ($chartIds, $nextCutoff): void {
                    $scope->when($chartIds !== [], fn (Builder $q) => $q->whereIn('running_chart_id', $chartIds))
                        ->orWhere(fn (Builder $q) => $q->whereNull('running_chart_id')
                            ->where('expense_date', '<', $nextCutoff));
                }))
            ->with('expense')
            ->orderBy('id')
            ->get();
        foreach ($recoveries as $recovery) {
            $recoverableAmount = $this->math->add((string) $recovery->net_amount, (string) ($recovery->markup_amount ?? '0'));
            if (! $this->math->isPositive($recoverableAmount)) {
                continue;
            }
            $additionsAmount = $this->math->add($additionsAmount, $recoverableAmount, 6);
            $expense = $recovery->expense;
            $lines[] = [
                'line_number' => $lineNum++,
                'description' => 'Expense recovery ['.$expense->expense_number.'] · '.$expense->expense_type->label().' · '.$expense->expense_date->toDateString(),
                'quantity' => '1.000000',
                'unit' => null,
                'unit_price' => $recoverableAmount,
                'discount_amount' => '0.000000',
                'tax_amount' => '0.000000',
                'line_total' => $recoverableAmount,
            ];
        }

        $queuedAdjustments = AgreementAdjustment::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('customer_agreement_id', $agreement->id)
            ->pendingCycleBilling()
            ->where(function (Builder $scope) use ($chartIds, $nextCutoff): void {
                $scope->when($chartIds !== [], fn (Builder $q) => $q->whereIn('running_chart_id', $chartIds))
                    ->orWhere(fn (Builder $q) => $q->whereNull('running_chart_id')
                        ->where(fn (Builder $dates) => $dates->whereNull('business_date')->orWhere('business_date', '<', $nextCutoff)));
            })
            ->orderBy('id')
            ->get();

        $deductionsAmount = '0.000000';
        foreach ($queuedAdjustments as $adj) {
            $adjAmt = (string) $adj->amount;
            if (! $this->math->isPositive($adjAmt)) {
                continue;
            }
            if ($adj->adjustment_type === AgreementAdjustmentType::DebitNote) {
                $additionsAmount = $this->math->add($additionsAmount, $adjAmt, 6);
                $lines[] = [
                    'line_number' => $lineNum++,
                    'description' => "Adjustment [{$adj->reference}] - {$adj->category->label()}: {$adj->reason}",
                    'quantity' => '1.000000',
                    'unit' => null,
                    'unit_price' => $adjAmt,
                    'discount_amount' => '0.000000',
                    'tax_amount' => '0.000000',
                    'line_total' => $adjAmt,
                ];
            } else {
                $deductionsAmount = $this->math->add($deductionsAmount, $adjAmt, 6);
            }
        }

        $additions = is_array($input['additions'] ?? null) ? $input['additions'] : [];
        foreach ($additions as $addition) {
            $addAmt = isset($addition['amount']) && is_numeric($addition['amount']) ? (string) $addition['amount'] : '0.000000';
            if ($this->math->compare($addAmt, '0.000000') > 0) {
                $additionsAmount = $this->math->add($additionsAmount, $addAmt, 6);
                $lines[] = [
                    'line_number' => $lineNum++,
                    'description' => (string) ($addition['description'] ?? 'Sundry Addition'),
                    'quantity' => '1.000000',
                    'unit' => null,
                    'unit_price' => $addAmt,
                    'discount_amount' => '0.000000',
                    'tax_amount' => '0.000000',
                    'line_total' => $addAmt,
                ];
            }
        }

        // Manual simulation deductions
        $deductions = is_array($input['deductions'] ?? null) ? $input['deductions'] : [];
        foreach ($deductions as $deduction) {
            $dedAmt = isset($deduction['amount']) && is_numeric($deduction['amount']) ? (string) $deduction['amount'] : '0.000000';
            if ($this->math->compare($dedAmt, '0.000000') > 0) {
                $deductionsAmount = $this->math->add($deductionsAmount, $dedAmt, 6);
            }
        }

        $grossSubtotal = $this->math->add(
            $baseRent,
            $this->math->add(
                $driverAmount,
                $this->math->add(
                    $excessKmAmount,
                    $this->math->add($overtimeAmount, $this->math->add($nightOutAmount, $this->math->add($tollsAmount, $additionsAmount, 6), 6), 6),
                    6
                ),
                6
            ),
            6
        );

        if ($this->math->compare($grossSubtotal, $deductionsAmount) < 0) {
            throw ValidationException::withMessages(['deductions' => ['Quotation deductions cannot exceed the gross charges.']]);
        }

        // Allocate deductions as discount_amount across positive charge lines (matching invoice creation)
        $remainingDiscount = $deductionsAmount;
        foreach ($lines as &$line) {
            if (! $this->math->isPositive($remainingDiscount)) {
                break;
            }
            $available = $this->math->mul((string) $line['quantity'], (string) $line['unit_price'], 6);
            if ($this->math->isPositive($available)) {
                $discountToApply = $this->math->compare($remainingDiscount, $available) >= 0 ? $available : $remainingDiscount;
                $line['discount_amount'] = $discountToApply;
                $line['line_total'] = $this->math->sub($available, $discountToApply, 6);
                $remainingDiscount = $this->math->sub($remainingDiscount, $discountToApply, 6);
            }
        }
        unset($line);

        $netSubtotal = $this->math->sub($grossSubtotal, $deductionsAmount);

        $hasExplicitTaxRate = isset($input['tax_rate']) && $input['tax_rate'] !== '' && $input['tax_rate'] !== null;
        if ($hasExplicitTaxRate) {
            $taxRate = (string) $input['tax_rate'];
            $taxAmount = $this->math->div($this->math->mul($netSubtotal, $taxRate, 6), '100.000000', 6);
            $grandTotal = $this->math->add($netSubtotal, $taxAmount, 6);
        } elseif ($lines !== []) {
            $invoiceLines = array_map(
                fn (array $line): InvoiceLineData => new InvoiceLineData(
                    lineNumber: (int) $line['line_number'],
                    description: (string) $line['description'],
                    quantity: (string) $line['quantity'],
                    unitPrice: (string) $line['unit_price'],
                    lineType: InvoiceLineType::Charge,
                    discountAmount: (string) $line['discount_amount'],
                ),
                $lines,
            );
            $prepared = $this->invoiceFactory->prepareTax(new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: InvoiceType::Sales,
                direction: InvoiceDirection::Outbound,
                invoiceDate: $today->toDateString(),
                currencyId: $agreement->currency_id,
                partyType: InvoicePartyType::Customer->value,
                partyId: $agreement->customer_id,
                lines: $invoiceLines,
            ));
            $taxCalc = $prepared->taxCalculation;
            $taxAmount = $this->math->sub($taxCalc->taxAmount, $taxCalc->withholdingAmount);
            $netSubtotal = $this->math->sub($this->math->add($taxCalc->totalAmount, $taxCalc->withholdingAmount), $taxAmount);
            $grandTotal = $taxCalc->totalAmount;
            $taxRate = $this->math->isPositive($netSubtotal) && $this->math->isPositive($taxAmount)
                ? rtrim(rtrim($this->math->div($this->math->mul($taxAmount, '100', 6), $netSubtotal, 4), '0'), '.')
                : '0';
            foreach ($prepared->lines as $idx => $preparedLine) {
                $lines[$idx]['tax_amount'] = $this->math->sub(
                    $preparedLine->taxAmount,
                    (string) ($preparedLine->metadata[InvoiceTaxMetadata::WITHHOLDING_AMOUNT] ?? '0.000000'),
                );
            }
        } else {
            $taxRate = '0';
            $taxAmount = '0.000000';
            $grandTotal = $netSubtotal;
        }

        $chartVehicles = $charts
            ->map(fn (RunningChart $c) => $c->vehicleUse?->vehicle?->registration_number ?? $c->vehicleUse?->vehicle?->vehicle_number)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $assignedVehicles = array_values(array_unique([...$custodyVehicleNumbers, ...$chartVehicles]));
        if ($assignedVehicles === [] && $vehicle !== null) {
            $assignedVehicles = [$vehicleNo];
        }
        $assignedDrivers = $charts->pluck('driver_name_snapshot')
            ->filter()
            ->reject(fn (string $name): bool => $name === 'Assigned Driver')
            ->unique()
            ->values()
            ->all();

        $partyCode = $agreement->party?->code ?? $agreement->party?->customer_number ?? '-';
        $partyPhone = $agreement->party?->phone ?? $agreement->party?->mobile ?? null;

        return [
            'quotation_number' => 'QUOT-'.$agreement->reference.'-ESTIMATE',
            'quotation_date' => $today->toDateString(),
            'currency_code' => $agreement->currency_code_snapshot,
            'direction' => 'outbound',
            'is_preview' => true,
            'persisted' => false,
            'party' => [
                'id' => $agreement->party?->id,
                'type' => 'customer',
                'name' => $agreement->party?->display_name ?? $agreement->party?->name ?? 'Valued Customer',
                'code' => $partyCode,
                'phone' => $partyPhone,
            ],
            'customer' => $agreement->party ? [
                'id' => $agreement->party->id,
                'name' => $agreement->party->display_name ?? $agreement->party->name,
                'code' => $partyCode,
                'email' => $agreement->party->email ?? null,
                'phone' => $partyPhone,
            ] : null,
            'vehicle' => [
                'id' => $vehicle?->id,
                'registration_number' => $vehicleNo,
                'make_model' => $vehicleMakeModel,
            ],
            'agreement' => [
                'id' => $agreement->id,
                'reference' => $agreement->reference,
                'billing_basis' => $agreement->basis->value,
                'starts_on' => $agreement->starts_on?->toDateString(),
                'ends_on' => $agreement->ends_on?->toDateString(),
            ],
            'billing_cycle' => null,
            'period' => [
                'from' => $fromStr,
                'until' => $untilStr,
                'period_days' => $daysInPeriod,
                'custody_days' => $custodyDays,
                'is_prorated' => $custodyDays < $daysInPeriod,
            ],
            'lines' => $lines,
            'line_items' => $lines,
            'telematics' => [
                'trips_count' => $charts->count(),
                'commercial_km' => $commercialKm,
                'normal_ot_hours' => $normalOtHours,
                'double_ot_hours' => $doubleOtHours,
                'triple_ot_hours' => $tripleOtHours,
                'night_outs' => $nightOutsCount,
                'assigned_vehicles' => $assignedVehicles,
                'assigned_drivers' => $assignedDrivers,
            ],
            'vehicle_attributions' => [],
            'driver_attributions' => [],
            'financial_breakdown' => [
                'base_rent' => $baseRent,
                'base_rent_amount' => $baseRent,
                'driver_amount' => $driverAmount,
                'excess_km' => $excessKmAmount,
                'excess_km_amount' => $excessKmAmount,
                'excess_km_distance' => $excessKm,
                'normal_ot_hours' => $normalOtHours,
                'normal_ot_amount' => $normalAmt,
                'double_ot_hours' => $doubleOtHours,
                'double_ot_amount' => $doubleAmt,
                'triple_ot_hours' => $tripleOtHours,
                'triple_ot_amount' => $tripleAmt,
                'overtime' => $overtimeAmount,
                'overtime_amount' => $overtimeAmount,
                'night_out' => $nightOutAmount,
                'night_out_amount' => $nightOutAmount,
                'night_outs_count' => $nightOutsCount,
                'tolls' => $tollsAmount,
                'tolls_amount' => $tollsAmount,
                'additions' => $additionsAmount,
                'additions_amount' => $additionsAmount,
                'deductions' => $deductionsAmount,
                'deductions_amount' => $deductionsAmount,
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $deductionsAmount,
                'net_subtotal' => $netSubtotal,
                'subtotal' => $netSubtotal,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'grand_total' => $grandTotal,
                'net_payable' => $grandTotal,
            ],
            'breakdown' => [
                'base_rent' => $baseRent,
                'base_rent_amount' => $baseRent,
                'driver_amount' => $driverAmount,
                'excess_km' => $excessKmAmount,
                'excess_km_amount' => $excessKmAmount,
                'excess_km_distance' => $excessKm,
                'normal_ot_hours' => $normalOtHours,
                'normal_ot_amount' => $normalAmt,
                'double_ot_hours' => $doubleOtHours,
                'double_ot_amount' => $doubleAmt,
                'triple_ot_hours' => $tripleOtHours,
                'triple_ot_amount' => $tripleAmt,
                'overtime' => $overtimeAmount,
                'overtime_amount' => $overtimeAmount,
                'night_out' => $nightOutAmount,
                'night_out_amount' => $nightOutAmount,
                'night_outs_count' => $nightOutsCount,
                'tolls' => $tollsAmount,
                'tolls_amount' => $tollsAmount,
                'additions' => $additionsAmount,
                'additions_amount' => $additionsAmount,
                'deductions' => $deductionsAmount,
                'deductions_amount' => $deductionsAmount,
                'gross_subtotal' => $grossSubtotal,
                'discount_total' => $deductionsAmount,
                'net_subtotal' => $netSubtotal,
                'subtotal' => $netSubtotal,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'grand_total' => $grandTotal,
                'net_payable' => $grandTotal,
            ],
        ];
    }

    public function previewOwnerBill(AgreementContext $context, array $input): array
    {
        $this->authorization->assertBilling($context, AgreementKind::Owner);

        $ownerAgreementId = (int) ($input['owner_agreement_id'] ?? $input['agreement_id'] ?? 0);
        if ($ownerAgreementId <= 0) {
            throw ValidationException::withMessages(['owner_agreement_id' => ['Select an owner agreement to preview.']]);
        }

        return $this->ownerSettlementBillingService->previewOwnerSettlementBill($context, $ownerAgreementId, $input);
    }
}
