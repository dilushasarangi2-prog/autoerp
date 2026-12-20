<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\DTOs\CreatePaymentData;
use Modules\Payment\DTOs\PaymentAllocationData;
use Modules\Payment\DTOs\PaymentLineData;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentMethodDirection;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Services\PaymentAllocationService;
use Modules\Payment\Services\PaymentCreationService;
use Modules\Payment\Services\PaymentDocumentLifecycleService;
use Modules\Payment\Services\PaymentPostingService;
use Modules\Tax\Services\TaxMasterDataService;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementAdjustmentCategory;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\BillingFinalizationMode;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpensePaidBy;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\BillingCycleItem;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\OwnerSettlementBillingService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalBillingDocumentService;
use Modules\VehicleRental\Services\RentalExpenseService;
use Modules\VehicleRental\Services\RentalInvoiceQuery;
use Modules\VehicleRental\Services\RunningChartService;
use Modules\VehicleRental\Services\TwoStageInvoicingService;
use Modules\VehicleRental\Services\VehicleProfitabilityReportService;
use Modules\VehicleRental\Services\VehicleUseService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Support\FinancePostingFixture;
use Tests\TestCase;

final class RunningChartAdjustmentsConsolidationTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    private const ROOT = '/api/v1/vehicle-rental';

    public function test_party_scope_customer_owner_and_atomic_both_with_entry_type_guards(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(array_merge(array_keys(RentalAuthorization::descriptions()), [
            InvoicePermission::VIEW,
            InvoicePermission::APPROVE,
            InvoicePermission::POST,
        ]));

        $combinedChartId = 0;
        $customerOnlyChartId = 0;
        $ownerOnlyChartId = 0;
        $reversedChartId = 0;
        $custAgId = 0;
        $ownAgId = 0;
        $useId = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use (
            $context,
            $customerData,
            $ownerData,
            &$combinedChartId,
            &$customerOnlyChartId,
            &$ownerOnlyChartId,
            &$reversedChartId,
            &$custAgId,
            &$ownAgId,
            &$useId,
        ): void {
            $agreements = app(AgreementService::class);
            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-09-30';
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';

            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $ownAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownAg = $agreements->change(AgreementKind::Owner, $context, $ownAg->id, $ownAg->row_version, AgreementAction::Activate);

            $custAgId = $custAg->id;
            $ownAgId = $ownAg->id;

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $custAg->id, $custAg->row_version, [
                'vehicle_id' => $ownAg->vehicle_id,
                'owner_agreement_id' => $ownAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '1000.000000',
                'reason' => 'Handover',
            ]);
            $useId = $use->id;

            $charts = app(RunningChartService::class);
            $combined = $charts->create($context, $use->id, $use->row_version, [
                'reference' => 'RC-COMB-01',
                'entry_type' => RunningChartEntryType::Combined->value,
                'starts_at' => '2026-09-05T08:00:00+00:00',
                'ends_at' => '2026-09-05T18:00:00+00:00',
                'start_odometer' => '1000.000000',
                'end_odometer' => '1050.000000',
                'commercial_km' => '50.000000',
            ]);
            $combined = $charts->change($context, $combined->id, $combined->row_version, RunningChartAction::Finalize, [], 'OK');
            $combinedChartId = $combined->id;

            $custChart = $charts->create($context, $use->id, $use->fresh()->row_version, [
                'reference' => 'RC-CUST-01',
                'entry_type' => RunningChartEntryType::Customer->value,
                'starts_at' => '2026-09-06T08:00:00+00:00',
                'ends_at' => '2026-09-06T18:00:00+00:00',
                'start_odometer' => '1050.000000',
                'end_odometer' => '1080.000000',
                'commercial_km' => '30.000000',
            ]);
            $custChart = $charts->change($context, $custChart->id, $custChart->row_version, RunningChartAction::Finalize, [], 'OK');
            $customerOnlyChartId = $custChart->id;

            $ownChart = $charts->create($context, $use->id, $use->fresh()->row_version, [
                'reference' => 'RC-OWN-01',
                'entry_type' => RunningChartEntryType::Owner->value,
                'starts_at' => '2026-09-07T08:00:00+00:00',
                'ends_at' => '2026-09-07T18:00:00+00:00',
                'start_odometer' => '1080.000000',
                'end_odometer' => '1100.000000',
                'commercial_km' => '20.000000',
            ]);
            $ownChart = $charts->change($context, $ownChart->id, $ownChart->row_version, RunningChartAction::Finalize, [], 'OK');
            $ownerOnlyChartId = $ownChart->id;

            $revChart = $charts->create($context, $use->id, $use->fresh()->row_version, [
                'reference' => 'RC-REV-01',
                'entry_type' => RunningChartEntryType::Combined->value,
                'starts_at' => '2026-09-08T08:00:00+00:00',
                'ends_at' => '2026-09-08T18:00:00+00:00',
                'start_odometer' => '1100.000000',
                'end_odometer' => '1120.000000',
                'commercial_km' => '20.000000',
            ]);
            $revChart = $charts->change($context, $revChart->id, $revChart->row_version, RunningChartAction::Finalize, [], 'OK');
            $revChart = $charts->change($context, $revChart->id, $revChart->row_version, RunningChartAction::Reverse, [], 'Entered in error');
            $reversedChartId = $revChart->id;
        });

        // 1. Atomic 'both' creation on Combined chart produces 2 correlated rows sharing correlation_group_id
        $bothRes = $this->postJson(self::ROOT.'/adjustments', [
            'party_scope' => 'both',
            'running_chart_id' => $combinedChartId,
            'customer_agreement_id' => $custAgId,
            'owner_agreement_id' => $ownAgId,
            'business_date' => '2026-09-05',
            'customer' => [
                'adjustment_type' => AgreementAdjustmentType::DebitNote->value,
                'category' => AgreementAdjustmentCategory::TollPass->value,
                'amount' => '1500.000000',
                'reason' => 'Expressway toll pass billed to customer',
            ],
            'owner' => [
                'adjustment_type' => AgreementAdjustmentType::CreditNote->value,
                'category' => AgreementAdjustmentCategory::TrafficFine->value,
                'amount' => '1000.000000',
                'reason' => 'Traffic fine deducted from owner',
            ],
        ])->assertCreated();

        $corrGroup = $bothRes->json('correlation_group_id');
        $this->assertNotEmpty($corrGroup);
        $custAdjId = $bothRes->json('customer_adjustment.id');
        $ownAdjId = $bothRes->json('owner_adjustment.id');
        $this->assertSame('both', $bothRes->json('customer_adjustment.party_scope'));
        $this->assertSame('both', $bothRes->json('owner_adjustment.party_scope'));
        $this->assertSame($combinedChartId, $bothRes->json('customer_adjustment.running_chart_id'));
        $this->assertSame($useId, $bothRes->json('customer_adjustment.vehicle_use_id'));

        $this->getJson(self::ROOT."/adjustments?kind=both&correlation_group_id={$corrGroup}")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // 2. Entry type & reversed chart validations
        $this->postJson(self::ROOT.'/adjustments', [
            'party_scope' => 'owner',
            'running_chart_id' => $customerOnlyChartId,
            'owner_agreement_id' => $ownAgId,
            'adjustment_type' => AgreementAdjustmentType::CreditNote->value,
            'category' => AgreementAdjustmentCategory::TrafficFine->value,
            'amount' => '500.000000',
            'reason' => 'Should reject owner adjustment on customer chart',
        ])->assertUnprocessable()->assertJsonValidationErrors('party_scope');

        $this->postJson(self::ROOT.'/adjustments', [
            'party_scope' => 'customer',
            'running_chart_id' => $ownerOnlyChartId,
            'customer_agreement_id' => $custAgId,
            'adjustment_type' => AgreementAdjustmentType::DebitNote->value,
            'category' => AgreementAdjustmentCategory::Parking->value,
            'amount' => '500.000000',
            'reason' => 'Should reject customer adjustment on owner chart',
        ])->assertUnprocessable()->assertJsonValidationErrors('party_scope');

        $this->postJson(self::ROOT.'/adjustments', [
            'party_scope' => 'both',
            'running_chart_id' => $customerOnlyChartId,
            'adjustment_type' => AgreementAdjustmentType::DebitNote->value,
            'category' => AgreementAdjustmentCategory::Other->value,
            'amount' => '500.000000',
            'reason' => 'Should reject both on customer-only chart',
        ])->assertUnprocessable()->assertJsonValidationErrors('party_scope');

        $this->postJson(self::ROOT.'/adjustments', [
            'running_chart_id' => $reversedChartId,
            'customer_agreement_id' => $custAgId,
            'adjustment_type' => AgreementAdjustmentType::DebitNote->value,
            'category' => AgreementAdjustmentCategory::CleaningFee->value,
            'amount' => '500.000000',
            'reason' => 'Should reject reversed chart',
        ])->assertUnprocessable()->assertJsonValidationErrors('running_chart_id');

        // 3. Voiding one correlated side leaves paired row intact
        $this->postJson(self::ROOT."/adjustments/{$custAdjId}/void", [
            'expected_version' => 1,
            'reason' => 'Entered wrong customer charge',
        ])->assertOk()->assertJsonPath('data.status', AgreementAdjustmentStatus::Voided->value);

        $this->getJson(self::ROOT."/adjustments/{$ownAdjId}")
            ->assertOk()
            ->assertJsonPath('data.status', AgreementAdjustmentStatus::Authorized->value);
    }

    public function test_chart_linked_vs_non_chart_scoping_and_reversal_guards(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_merge(array_keys(RentalAuthorization::descriptions()), [
            InvoicePermission::VIEW,
            InvoicePermission::APPROVE,
            InvoicePermission::POST,
        ]));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

            $agreements = app(AgreementService::class);
            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-10-31';
            $customerData['terms'] = ['base_rate' => '10000.000000', 'excess_km_rate' => '0', 'included_km' => '0'];
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-10-31';
            $ownerData['terms'] = ['base_rate' => '8000.000000', 'excess_km_rate' => '0', 'included_km' => '0'];

            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $ownAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownAg = $agreements->change(AgreementKind::Owner, $context, $ownAg->id, $ownAg->row_version, AgreementAction::Activate);

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $custAg->id, $custAg->row_version, [
                'vehicle_id' => $ownAg->vehicle_id,
                'owner_agreement_id' => $ownAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-10-31T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '1000.000000',
                'reason' => 'Handover',
            ]);
            $useId = $use->id;

            $charts = app(RunningChartService::class);
            $sepChart = $charts->create($context, $use->id, $use->row_version, [
                'reference' => 'RC-SEP-1',
                'starts_at' => '2026-09-29T08:00:00+00:00',
                'ends_at' => '2026-09-29T18:00:00+00:00',
                'start_odometer' => '1000.000000',
                'end_odometer' => '1020.000000',
                'commercial_km' => '20.000000',
            ]);
            $sepChart = $charts->change($context, $sepChart->id, $sepChart->row_version, RunningChartAction::Finalize, ['reason' => 'Finalized']);

            $octChart = $charts->create($context, $use->id, $use->fresh()->row_version, [
                'reference' => 'RC-OCT-1',
                'starts_at' => '2026-10-02T08:00:00+00:00',
                'ends_at' => '2026-10-02T18:00:00+00:00',
                'start_odometer' => '1020.000000',
                'end_odometer' => '1040.000000',
                'commercial_km' => '20.000000',
            ]);
            $octChart = $charts->change($context, $octChart->id, $octChart->row_version, RunningChartAction::Finalize, ['reason' => 'Finalized']);

            // 1. Chart-linked adjustment on RC-SEP with October business_date -> MUST follow RC-SEP into Sept cycle
            $adjSep = new AgreementAdjustment;
            $adjSep->tenant_id = $context->tenantId;
            $adjSep->organization_unit_id = $context->organizationUnitId;
            $adjSep->customer_agreement_id = $custAg->id;
            $adjSep->running_chart_id = $sepChart->id;
            $adjSep->vehicle_use_id = $use->id;
            $adjSep->vehicle_id = $ownAg->vehicle_id;
            $adjSep->business_date = '2026-10-03';
            $adjSep->adjustment_type = AgreementAdjustmentType::DebitNote;
            $adjSep->category = AgreementAdjustmentCategory::TollPass;
            $adjSep->status = AgreementAdjustmentStatus::Authorized;
            $adjSep->amount = '500.000000';
            $adjSep->original_amount = '500.000000';
            $adjSep->tax_amount = '0.000000';
            $adjSep->reason = 'Delayed Sept trip toll pass';
            $adjSep->actor_id = $context->actorId;
            $adjSep->authorized_by_user_id = $context->actorId;
            $adjSep->authorized_at = now();
            $adjSep->row_version = 1;
            $adjSep->save();

            // 2. Unlinked adjustment with October business_date -> MUST NOT enter Sept cycle
            $adjUnlinkedOct = new AgreementAdjustment;
            $adjUnlinkedOct->tenant_id = $context->tenantId;
            $adjUnlinkedOct->organization_unit_id = $context->organizationUnitId;
            $adjUnlinkedOct->customer_agreement_id = $custAg->id;
            $adjUnlinkedOct->business_date = '2026-10-03';
            $adjUnlinkedOct->adjustment_type = AgreementAdjustmentType::DebitNote;
            $adjUnlinkedOct->category = AgreementAdjustmentCategory::Other;
            $adjUnlinkedOct->status = AgreementAdjustmentStatus::Authorized;
            $adjUnlinkedOct->amount = '700.000000';
            $adjUnlinkedOct->original_amount = '700.000000';
            $adjUnlinkedOct->tax_amount = '0.000000';
            $adjUnlinkedOct->reason = 'October unlinked charge';
            $adjUnlinkedOct->actor_id = $context->actorId;
            $adjUnlinkedOct->authorized_by_user_id = $context->actorId;
            $adjUnlinkedOct->authorized_at = now();
            $adjUnlinkedOct->row_version = 1;
            $adjUnlinkedOct->save();

            // 3. Chart-linked adjustment on RC-OCT (with Sept business_date) -> MUST NOT enter Sept cycle
            $adjOctChart = new AgreementAdjustment;
            $adjOctChart->tenant_id = $context->tenantId;
            $adjOctChart->organization_unit_id = $context->organizationUnitId;
            $adjOctChart->customer_agreement_id = $custAg->id;
            $adjOctChart->running_chart_id = $octChart->id;
            $adjOctChart->business_date = '2026-09-28';
            $adjOctChart->adjustment_type = AgreementAdjustmentType::DebitNote;
            $adjOctChart->category = AgreementAdjustmentCategory::Parking;
            $adjOctChart->status = AgreementAdjustmentStatus::Authorized;
            $adjOctChart->amount = '900.000000';
            $adjOctChart->original_amount = '900.000000';
            $adjOctChart->tax_amount = '0.000000';
            $adjOctChart->reason = 'Oct trip parking booked early';
            $adjOctChart->actor_id = $context->actorId;
            $adjOctChart->authorized_by_user_id = $context->actorId;
            $adjOctChart->authorized_at = now();
            $adjOctChart->row_version = 1;
            $adjOctChart->save();

            // Reversal guard blocks reversing RC-SEP while active adjustment exists
            try {
                $charts->change($context, $sepChart->id, $sepChart->row_version, RunningChartAction::Reverse, [], 'Test');
                $this->fail('Expected ConflictHttpException when active adjustment links to chart.');
            } catch (ConflictHttpException $e) {
                $this->assertStringContainsString('Void active linked agreement adjustments', $e->getMessage());
            }

            // Quotation preview for Sept includes Base (10000) + adjSep (500) = 10500 (excludes Oct unlinked & RC-OCT)
            $docs = app(RentalBillingDocumentService::class);
            $quot = $docs->previewQuotation($context, [
                'agreement_id' => $custAg->id,
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
            ]);
            $this->assertSame('10500.000000', $quot['financial_breakdown']['net_subtotal']);

            // Cycle preview & finalization for Sept pulls ONLY $adjSep (500) and leaves zero draft duplicates
            $invoicing = app(TwoStageInvoicingService::class);
            $cycle = $invoicing->createCycle(AgreementKind::Customer, $context, $custAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'billing_mode' => 'with_running_chart',
                'finalization_mode' => 'consolidated_revision',
                'issue_initial_invoice' => false,
            ]);
            $cycle = $invoicing->attachRunningCharts($context, $cycle->id, [$sepChart->id], $cycle->row_version);

            $this->assertSame(0, BillingCycleItem::query()->where('billing_cycle_id', $cycle->id)
                ->where('description', 'like', 'Adjustment [ADJ-%')->count());

            $preview = $invoicing->previewFinalStage($context, $cycle->id);
            $this->assertSame('10500.000000', $preview['net_subtotal']);
            $adjLine = collect($preview['line_items'])->firstWhere('running_chart_id', $sepChart->id);
            $this->assertNotNull($adjLine);
            $this->assertSame('500.000000', $adjLine['amount']);

            $finalized = $invoicing->finalize($context, $cycle->id, [
                'finalization_mode' => BillingFinalizationMode::ConsolidatedRevision->value,
                'invoice_date' => '2026-09-30',
                'preview_token' => $preview['preview_token'],
            ], (int) $cycle->fresh()->row_version);

            $this->assertSame(BillingCycleStatus::Finalized, $finalized->status);
            $this->assertSame('10500.000000', $finalized->finalInvoice->grand_total);
            $this->assertSame(AgreementAdjustmentStatus::Applied, $adjSep->fresh()->status);
            $this->assertSame(AgreementAdjustmentStatus::Authorized, $adjUnlinkedOct->fresh()->status);
            $this->assertSame(AgreementAdjustmentStatus::Authorized, $adjOctChart->fresh()->status);
        });
    }

    public function test_owner_reimbursement_pass_through_wht_profitability_and_owner_cycle_guard(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_merge(array_keys(RentalAuthorization::descriptions()), [
            InvoicePermission::VIEW,
            InvoicePermission::APPROVE,
            InvoicePermission::POST,
        ]));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

            $agreements = app(AgreementService::class);
            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-09-30';
            $customerData['terms'] = ['base_rate' => '20000.000000', 'excess_km_rate' => '0', 'included_km' => '0'];
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['terms'] = ['base_rate' => '10000.000000', 'excess_km_rate' => '0', 'included_km' => '0'];

            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $ownAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownAg = $agreements->change(AgreementKind::Owner, $context, $ownAg->id, $ownAg->row_version, AgreementAction::Activate);

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $custAg->id, $custAg->row_version, [
                'vehicle_id' => $ownAg->vehicle_id,
                'owner_agreement_id' => $ownAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '1000.000000',
                'reason' => 'Handover',
            ]);
            $useId = $use->id;
            $chart = app(RunningChartService::class)->create($context, $use->id, $use->row_version, [
                'reference' => 'RC-PASS-1',
                'starts_at' => '2026-09-10T08:00:00+00:00',
                'ends_at' => '2026-09-10T18:00:00+00:00',
                'start_odometer' => '1000.000000',
                'end_odometer' => '1050.000000',
                'commercial_km' => '50.000000',
            ]);
            $chart = app(RunningChartService::class)->change($context, $chart->id, $chart->row_version, RunningChartAction::Finalize, ['reason' => 'Done']);

            // Owner paid Rs. 1,000 toll -> OwnerReimbursement (1000) + CustomerRecovery (1000 + 200 markup = 1200)
            $expenseSvc = app(RentalExpenseService::class);
            $expense = $expenseSvc->create([
                'vehicle_id' => $ownAg->vehicle_id,
                'vehicle_use_id' => $use->id,
                'running_chart_id' => $chart->id,
                'customer_agreement_id' => $custAg->id,
                'expense_type' => RentalExpenseType::Toll->value,
                'paid_by' => RentalExpensePaidBy::Owner->value,
                'expense_date' => '2026-09-10',
                'currency_id' => $ownAg->currency_id,
                'net_amount' => '1000.000000',
                'tax_amount' => '0.000000',
                'reference_number' => 'TOLL-OWN-1',
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);

            // Reversal guard blocks reversing chart while active expense links to it
            try {
                app(RunningChartService::class)->change($context, $chart->id, $chart->row_version, RunningChartAction::Reverse, [], 'Wait');
                $this->fail('Expected ConflictHttpException when active expense links to chart.');
            } catch (ConflictHttpException $e) {
                $this->assertStringContainsString('active linked rental expenses', $e->getMessage());
            }

            $expense = $expenseSvc->transition($expense, RentalExpenseStatus::Submitted, $expense->row_version, $context->actorId);
            $expense = $expenseSvc->transition($expense, RentalExpenseStatus::Approved, $expense->row_version, $context->actorId);
            $expense = $expenseSvc->transition($expense, RentalExpenseStatus::Allocated, $expense->row_version, $context->actorId, [
                [
                    'allocation_type' => RentalExpenseAllocationType::OwnerReimbursement->value,
                    'target_owner_agreement_id' => $ownAg->id,
                    'net_amount' => '1000.000000',
                    'tax_amount' => '0.000000',
                ],
                [
                    'allocation_type' => RentalExpenseAllocationType::CustomerRecovery->value,
                    'target_customer_agreement_id' => $custAg->id,
                    'net_amount' => '1000.000000',
                    'tax_amount' => '0.000000',
                    'markup_amount' => '200.000000',
                ],
            ]);

            $custRecovery = $expense->allocations->firstWhere('allocation_type', RentalExpenseAllocationType::CustomerRecovery);
            $this->assertSame('1200.000000', $custRecovery->total_amount);

            // Guard blocks direct owner cycle finalize when pending OwnerReimbursement exists
            $invoicing = app(TwoStageInvoicingService::class);
            $ownerCycle = $invoicing->createCycle(AgreementKind::Owner, $context, $ownAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'billing_mode' => 'with_running_chart',
                'issue_initial_invoice' => false,
            ]);
            $ownerCycle = $invoicing->attachRunningCharts($context, $ownerCycle->id, [$chart->id], $ownerCycle->row_version);
            try {
                $invoicing->finalize($context, $ownerCycle->id, [
                    'finalization_mode' => BillingFinalizationMode::ConsolidatedRevision->value,
                    'invoice_date' => '2026-09-30',
                ], $ownerCycle->row_version);
                $this->fail('Expected ValidationException guarding owner cycle with pending owner reimbursements.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('cycle', $e->errors());
            }

            // Owner Settlement Bill consolidates Base (10000) + Reimbursement (1000) with WHT 5% strictly on 10000 (= 500) -> net 10500
            $settlementSvc = app(OwnerSettlementBillingService::class);
            $preview = $settlementSvc->previewOwnerSettlementBill($context, $ownAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '5',
                'invoice_date' => '2026-09-30',
            ]);
            $this->assertSame('1000.000000', $preview['financial_breakdown']['reimbursement_amount']);
            $this->assertSame('500.000000', $preview['financial_breakdown']['wht_amount']);
            $this->assertSame('10500.000000', $preview['financial_breakdown']['net_payable']);

            $bill = $settlementSvc->generateOwnerSettlementBill($context, $ownAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'wht_rate' => '5',
                'invoice_date' => '2026-09-30',
                'expected_version' => $ownAg->fresh()->row_version,
                'preview_token' => $preview['preview_token'],
            ]);
            $this->assertSame('10500.000000', $bill->grand_total);
            $this->assertTrue(app(RentalInvoiceQuery::class)->forAgreement($context, $ownAg)->whereKey($bill->id)->exists());

            // Post bill and confirm VehicleProfitabilityReportService does NOT double-count the Rs 1,000 reimbursement
            $statusSvc = app(InvoiceStatusService::class);
            $bill = $statusSvc->transition($bill, InvoiceStatus::Approved, $context->actorId, 'Approve');
            $bill = $statusSvc->transition($bill, InvoiceStatus::Posted, $context->actorId, 'Post');

            $profitability = app(VehicleProfitabilityReportService::class)->generate($context, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'vehicle_id' => $ownAg->vehicle_id,
            ]);
            $bucket = $profitability['rows'][0]['by_currency'][0];
            $this->assertSame('10000.000000', $bucket['owner_lease_cost']);
            $this->assertSame('1000.000000', $bucket['toll_cost']);

            // Standalone billAllocation ALSO works when markup_amount > 0!
            $standaloneInv = $expenseSvc->billAllocation($custRecovery, $context, [
                'expected_allocation_version' => $custRecovery->row_version,
                'expected_agreement_version' => $custAg->fresh()->row_version,
                'invoice_date' => '2026-09-12',
            ]);
            $this->assertSame('1200.000000', $standaloneInv->grand_total);
        });
    }

    public function test_multi_vehicle_attribution_and_zero_net_consolidated_cycle(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_merge(array_keys(RentalAuthorization::descriptions()), [
            InvoicePermission::VIEW,
            InvoicePermission::APPROVE,
            InvoicePermission::POST,
        ]));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

            $veh2 = DB::table('vehicles')->insertGetId([
                'tenant_id' => $context->tenantId,
                'vehicle_number' => 'VEH-2',
                'registration_number' => 'VEH-0002',
                'status' => 'active',
            ]);

            $agreements = app(AgreementService::class);
            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-09-30';
            $customerData['terms'] = ['base_rate' => '15000.000000', 'excess_km_rate' => '0', 'included_km' => '0'];
            $own1Data = array_replace($ownerData, ['starts_on' => '2026-09-01', 'ends_on' => '2026-09-30', 'reference' => 'OWN-A']);
            $own2Data = array_replace($ownerData, ['starts_on' => '2026-09-01', 'ends_on' => '2026-09-30', 'reference' => 'OWN-B', 'vehicle_id' => $veh2]);

            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $own1 = $agreements->create(AgreementKind::Owner, $context, $own1Data);
            $own1 = $agreements->change(AgreementKind::Owner, $context, $own1->id, $own1->row_version, AgreementAction::Activate);
            $own2 = $agreements->create(AgreementKind::Owner, $context, $own2Data);
            $own2 = $agreements->change(AgreementKind::Owner, $context, $own2->id, $own2->row_version, AgreementAction::Activate);

            $uses = app(VehicleUseService::class);
            $use1 = $uses->plan($context, $custAg->id, $custAg->row_version, [
                'vehicle_id' => $own1->vehicle_id,
                'owner_agreement_id' => $own1->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-09-10T18:00:00+00:00',
            ]);
            $use1 = $uses->transition($context, $use1->id, $use1->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '100.000000',
                'reason' => 'V1',
            ]);
            $use2 = $uses->plan($context, $custAg->id, $custAg->fresh()->row_version, [
                'vehicle_id' => $veh2,
                'owner_agreement_id' => $own2->id,
                'replaces_use_id' => $use1->id,
                'starts_at' => '2026-09-11T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use2 = $uses->transition($context, $use2->id, $use2->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-11T08:00:00+00:00',
                'odometer' => '200.000000',
                'reason' => 'V2',
            ]);

            $charts = app(RunningChartService::class);
            $c1 = $charts->create($context, $use1->id, $use1->row_version, [
                'reference' => 'RC-V1',
                'starts_at' => '2026-09-05T08:00:00+00:00',
                'ends_at' => '2026-09-05T18:00:00+00:00',
                'start_odometer' => '100.000000',
                'end_odometer' => '120.000000',
                'commercial_km' => '20.000000',
            ]);
            $c1 = $charts->change($context, $c1->id, $c1->row_version, RunningChartAction::Finalize, ['reason' => 'OK']);
            $c2 = $charts->create($context, $use2->id, $use2->row_version, [
                'reference' => 'RC-V2',
                'starts_at' => '2026-09-15T08:00:00+00:00',
                'ends_at' => '2026-09-15T18:00:00+00:00',
                'start_odometer' => '200.000000',
                'end_odometer' => '240.000000',
                'commercial_km' => '40.000000',
            ]);
            $c2 = $charts->change($context, $c2->id, $c2->row_version, RunningChartAction::Finalize, ['reason' => 'OK']);

            // Agreement-level CreditNote equal to Base Rent (15000.000000) -> zero-net consolidated cycle & multi-vehicle attribution
            $credit = new AgreementAdjustment;
            $credit->tenant_id = $context->tenantId;
            $credit->organization_unit_id = $context->organizationUnitId;
            $credit->customer_agreement_id = $custAg->id;
            $credit->business_date = '2026-09-25';
            $credit->adjustment_type = AgreementAdjustmentType::CreditNote;
            $credit->category = AgreementAdjustmentCategory::CommercialRebate;
            $credit->status = AgreementAdjustmentStatus::Authorized;
            $credit->amount = '15000.000000';
            $credit->original_amount = '15000.000000';
            $credit->tax_amount = '0.000000';
            $credit->reason = 'Full promotional month rebate';
            $credit->actor_id = $context->actorId;
            $credit->authorized_by_user_id = $context->actorId;
            $credit->authorized_at = now();
            $credit->row_version = 1;
            $credit->save();

            $invoicing = app(TwoStageInvoicingService::class);
            $cycle = $invoicing->createCycle(AgreementKind::Customer, $context, $custAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'billing_mode' => 'with_running_chart',
                'finalization_mode' => 'consolidated_revision',
                'issue_initial_invoice' => true,
                'invoice_date' => '2026-09-01',
            ]);
            $cycle = $invoicing->attachRunningCharts($context, $cycle->id, [$c1->id, $c2->id], $cycle->row_version);

            $preview = $invoicing->previewFinalStage($context, $cycle->id);
            $this->assertSame('0.000000', $preview['net_subtotal']);
            $this->assertCount(2, $preview['vehicle_attributions']);
            $totalAttributedDeductions = array_reduce(
                $preview['vehicle_attributions'],
                fn (string $carry, array $va): string => bcadd($carry, $va['attributed_deductions'], 6),
                '0.000000',
            );
            $this->assertSame('15000.000000', $totalAttributedDeductions);

            $finalized = $invoicing->finalize($context, $cycle->id, [
                'finalization_mode' => BillingFinalizationMode::ConsolidatedRevision->value,
                'invoice_date' => '2026-09-30',
                'preview_token' => $preview['preview_token'],
            ], (int) $cycle->fresh()->row_version);

            $this->assertSame(BillingCycleStatus::Finalized, $finalized->status);
            $this->assertSame('0.000000', $finalized->finalInvoice->grand_total);
            $this->assertSame(InvoiceStatus::Void, $finalized->initialInvoice->refresh()->status);
            $this->assertSame(AgreementAdjustmentStatus::Applied, $credit->fresh()->status);
        });
    }

    public function test_zero_net_consolidated_cycle_with_posted_vat_initial_invoice_and_partial_payment(): void
    {
        [$context, $customerData] = $this->fixture();
        $this->grant($context, [
            ...array_keys(RentalAuthorization::descriptions()),
            InvoicePermission::VIEW,
            InvoicePermission::APPROVE,
            InvoicePermission::POST,
            PaymentPermission::PAYMENTS_ALLOCATE,
        ]);

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);
            FinancePostingFixture::seedCustomerPaymentProfiles($context->tenantId, $context->organizationUnitId);

            $taxes = app(TaxMasterDataService::class);
            $tax = $taxes->saveTax([
                'tenant_id' => $context->tenantId,
                'organization_unit_id' => $context->organizationUnitId,
                'code' => 'ZERO-NET-VAT',
                'name' => 'VAT 10%',
                'tax_type' => 'VAT',
                'calculation_method' => 'exclusive',
                'payable' => true,
                'active' => true,
            ]);
            $taxes->saveRate($tax, ['rate' => '10', 'effective_from' => '2026-09-01', 'effective_to' => null, 'active' => true]);
            $taxes->saveGroup([
                'tenant_id' => $context->tenantId,
                'organization_unit_id' => $context->organizationUnitId,
                'code' => 'ZERO-NET-VAT-GRP',
                'name' => 'Default VAT',
                'is_default' => true,
                'active' => true,
            ], [['tax_id' => $tax->id, 'sequence' => 1, 'active' => true]]);

            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-09-30';
            $customerData['terms'] = ['base_rate' => '10000.000000'];
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);

            $invoicing = app(TwoStageInvoicingService::class);
            $cycle = $invoicing->createCycle(AgreementKind::Customer, $context, $custAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'finalization_mode' => 'consolidated_revision',
                'issue_initial_invoice' => true,
                'invoice_date' => '2026-09-01',
            ]);

            $initialInvoice = $cycle->initialInvoice;
            $this->assertSame('11000.000000', $initialInvoice->grand_total);
            $invoiceStatusSvc = app(InvoiceStatusService::class);
            $initialInvoice = $invoiceStatusSvc->transition($initialInvoice, InvoiceStatus::Approved, $context->actorId);
            $initialInvoice = $invoiceStatusSvc->transition($initialInvoice, InvoiceStatus::Posted, $context->actorId);

            $paymentMethodId = (int) DB::table('payment_methods')->insertGetId([
                'tenant_id' => $context->tenantId,
                'scope_key' => 'tenant:'.$context->tenantId,
                'code' => 'CASH-ZERONET',
                'name' => 'Cash',
                'method_type' => PaymentMethodType::Cash->value,
                'direction_allowed' => PaymentMethodDirection::Both->value,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $payment = app(PaymentCreationService::class)->create(new CreatePaymentData(
                tenantId: $context->tenantId,
                paymentType: PaymentType::CustomerReceipt,
                direction: PaymentDirection::Inbound,
                paymentDate: '2026-09-05',
                organizationUnitId: $context->organizationUnitId,
                partyType: 'customer',
                partyId: (int) $custAg->customer_id,
                currencyId: (int) $custAg->currency_id,
                lines: [new PaymentLineData(amount: '5000.000000', paymentMethodId: $paymentMethodId)],
            ));
            $lifecycle = app(PaymentDocumentLifecycleService::class);
            $payment = $lifecycle->submit($payment, (int) $payment->row_version);
            $payment = $lifecycle->approve($payment, (int) $payment->row_version);
            $payment = app(PaymentPostingService::class)->post($payment, (int) $payment->row_version);
            app(PaymentAllocationService::class)->allocate(
                $payment,
                [new PaymentAllocationData(invoiceId: $initialInvoice->id, allocatedAmount: '5000.000000', allocationDate: '2026-09-05')],
                (int) $payment->row_version,
                $context->actorId,
            );

            // Full 10,000 rebate reduces net subtotal to 0.000000
            $rebate = new AgreementAdjustment;
            $rebate->tenant_id = $context->tenantId;
            $rebate->organization_unit_id = $context->organizationUnitId;
            $rebate->customer_agreement_id = $custAg->id;
            $rebate->business_date = '2026-09-20';
            $rebate->adjustment_type = AgreementAdjustmentType::CreditNote;
            $rebate->category = AgreementAdjustmentCategory::CommercialRebate;
            $rebate->status = AgreementAdjustmentStatus::Authorized;
            $rebate->amount = '10000.000000';
            $rebate->original_amount = '10000.000000';
            $rebate->tax_amount = '0.000000';
            $rebate->reason = 'Full service waiver';
            $rebate->actor_id = $context->actorId;
            $rebate->authorized_by_user_id = $context->actorId;
            $rebate->authorized_at = now();
            $rebate->row_version = 1;
            $rebate->save();

            $preview = $invoicing->previewFinalStage($context, $cycle->id);
            $this->assertSame('0.000000', $preview['net_subtotal']);

            $finalized = $invoicing->finalize($context, $cycle->id, [
                'finalization_mode' => BillingFinalizationMode::ConsolidatedRevision->value,
                'invoice_date' => '2026-09-30',
                'preview_token' => $preview['preview_token'],
            ], (int) $cycle->fresh()->row_version);

            $this->assertSame(BillingCycleStatus::Finalized, $finalized->status);
            $this->assertSame('0.000000', $finalized->finalInvoice->grand_total);
            $this->assertSame('0.000000', $finalized->initialInvoice->refresh()->balance_due);
            $this->assertSame('0.000000', $finalized->total_paid_amount);
            $this->assertSame(AgreementAdjustmentStatus::Applied, $rebate->fresh()->status);
        });
    }

    public function test_rental_expense_allocation_enforces_chart_entry_type_and_company_pass_through_guards(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_keys(RentalAuthorization::descriptions()));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            $agreements = app(AgreementService::class);
            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-09-30';
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $ownAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownAg = $agreements->change(AgreementKind::Owner, $context, $ownAg->id, $ownAg->row_version, AgreementAction::Activate);

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $custAg->id, $custAg->row_version, [
                'vehicle_id' => $ownAg->vehicle_id,
                'owner_agreement_id' => $ownAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '1000.000000',
                'reason' => 'Handover',
            ]);

            $charts = app(RunningChartService::class);
            $custChart = $charts->create($context, $use->id, $use->row_version, [
                'reference' => 'RC-EXP-CUST',
                'entry_type' => RunningChartEntryType::Customer->value,
                'starts_at' => '2026-09-05T08:00:00+00:00',
                'ends_at' => '2026-09-05T18:00:00+00:00',
                'start_odometer' => '1000.000000',
                'end_odometer' => '1020.000000',
                'commercial_km' => '20.000000',
            ]);
            $ownChart = $charts->create($context, $use->id, $use->fresh()->row_version, [
                'reference' => 'RC-EXP-OWN',
                'entry_type' => RunningChartEntryType::Owner->value,
                'starts_at' => '2026-09-06T08:00:00+00:00',
                'ends_at' => '2026-09-06T18:00:00+00:00',
                'start_odometer' => '1020.000000',
                'end_odometer' => '1040.000000',
                'commercial_km' => '20.000000',
            ]);

            $expenseSvc = app(RentalExpenseService::class);

            // 1. Customer-only chart rejects OwnerDeduction
            $e1 = $expenseSvc->create([
                'vehicle_id' => $ownAg->vehicle_id,
                'vehicle_use_id' => $use->id,
                'running_chart_id' => $custChart->id,
                'expense_type' => RentalExpenseType::Parking->value,
                'paid_by' => RentalExpensePaidBy::Company->value,
                'expense_date' => '2026-09-05',
                'currency_id' => $ownAg->currency_id,
                'net_amount' => '300.000000',
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);
            $e1 = $expenseSvc->transition($e1, RentalExpenseStatus::Submitted, $e1->row_version, $context->actorId);
            $e1 = $expenseSvc->transition($e1, RentalExpenseStatus::Approved, $e1->row_version, $context->actorId);
            try {
                $expenseSvc->transition($e1, RentalExpenseStatus::Allocated, $e1->row_version, $context->actorId, [[
                    'allocation_type' => RentalExpenseAllocationType::OwnerDeduction->value,
                    'target_owner_agreement_id' => $ownAg->id,
                    'net_amount' => '300.000000',
                ]]);
                $this->fail('Expected ValidationException rejecting OwnerDeduction on Customer-only chart.');
            } catch (ValidationException $ex) {
                $this->assertArrayHasKey('allocations', $ex->errors());
            }

            // 2. Owner-only chart rejects CustomerRecovery
            $e2 = $expenseSvc->create([
                'vehicle_id' => $ownAg->vehicle_id,
                'vehicle_use_id' => $use->id,
                'running_chart_id' => $ownChart->id,
                'expense_type' => RentalExpenseType::Fuel->value,
                'paid_by' => RentalExpensePaidBy::Company->value,
                'expense_date' => '2026-09-06',
                'currency_id' => $ownAg->currency_id,
                'net_amount' => '400.000000',
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);
            $e2 = $expenseSvc->transition($e2, RentalExpenseStatus::Submitted, $e2->row_version, $context->actorId);
            $e2 = $expenseSvc->transition($e2, RentalExpenseStatus::Approved, $e2->row_version, $context->actorId);
            try {
                $expenseSvc->transition($e2, RentalExpenseStatus::Allocated, $e2->row_version, $context->actorId, [[
                    'allocation_type' => RentalExpenseAllocationType::CustomerRecovery->value,
                    'target_customer_agreement_id' => $custAg->id,
                    'net_amount' => '400.000000',
                ]]);
                $this->fail('Expected ValidationException rejecting CustomerRecovery on Owner-only chart.');
            } catch (ValidationException $ex) {
                $this->assertArrayHasKey('allocations', $ex->errors());
            }

            // 3. Company-paid expense rejects 100% CompanyCost + 100% EmployeeReimbursement double-pool
            $empId = (int) DB::table('hr_employees')->insertGetId([
                'tenant_id' => $context->tenantId,
                'organization_unit_id' => $context->organizationUnitId,
                'employee_number' => 'EMP-PASS-1',
                'first_name' => 'John',
                'last_name' => 'Driver',
                'display_name' => 'John Driver',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            try {
                $expenseSvc->transition($e1->fresh(), RentalExpenseStatus::Allocated, $e1->fresh()->row_version, $context->actorId, [
                    ['allocation_type' => RentalExpenseAllocationType::CompanyCost->value, 'net_amount' => '300.000000'],
                    ['allocation_type' => RentalExpenseAllocationType::EmployeeReimbursement->value, 'employee_id' => $empId, 'net_amount' => '300.000000'],
                ]);
                $this->fail('Expected InvalidArgumentException rejecting company-paid double allocation.');
            } catch (\InvalidArgumentException $ex) {
                $this->assertStringContainsString('Total allocated amount must match', $ex->getMessage());
            }
        });
    }

    public function test_owner_settlement_preview_includes_chart_badges_and_owner_cycle_guard_scopes_charts(): void
    {
        [$context, $customerData, $ownerData] = $this->fixture();
        $this->grant($context, array_merge(array_keys(RentalAuthorization::descriptions()), [
            InvoicePermission::VIEW,
            InvoicePermission::APPROVE,
            InvoicePermission::POST,
        ]));

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

            $agreements = app(AgreementService::class);
            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-10-31';
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-10-31';
            $ownerData['terms'] = ['base_rate' => '10000.000000'];

            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $ownAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownAg = $agreements->change(AgreementKind::Owner, $context, $ownAg->id, $ownAg->row_version, AgreementAction::Activate);

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $custAg->id, $custAg->row_version, [
                'vehicle_id' => $ownAg->vehicle_id,
                'owner_agreement_id' => $ownAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-10-31T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '1000.000000',
                'reason' => 'Handover',
            ]);

            $charts = app(RunningChartService::class);
            $sepChart = $charts->create($context, $use->id, $use->row_version, [
                'reference' => 'RC-OWN-SEP',
                'entry_type' => RunningChartEntryType::Combined->value,
                'starts_at' => '2026-09-10T08:00:00+00:00',
                'ends_at' => '2026-09-10T18:00:00+00:00',
                'start_odometer' => '1000.000000',
                'end_odometer' => '1020.000000',
                'commercial_km' => '20.000000',
            ]);
            $sepChart = $charts->change($context, $sepChart->id, $sepChart->row_version, RunningChartAction::Finalize, ['reason' => 'OK']);

            $octChart = $charts->create($context, $use->id, $use->fresh()->row_version, [
                'reference' => 'RC-OWN-OCT',
                'entry_type' => RunningChartEntryType::Combined->value,
                'starts_at' => '2026-10-05T08:00:00+00:00',
                'ends_at' => '2026-10-05T18:00:00+00:00',
                'start_odometer' => '1020.000000',
                'end_odometer' => '1040.000000',
                'commercial_km' => '20.000000',
            ]);
            $octChart = $charts->change($context, $octChart->id, $octChart->row_version, RunningChartAction::Finalize, ['reason' => 'OK']);

            // Pending adjustment on sepChart + pending reimbursement on sepChart
            $adj = new AgreementAdjustment;
            $adj->tenant_id = $context->tenantId;
            $adj->organization_unit_id = $context->organizationUnitId;
            $adj->owner_agreement_id = $ownAg->id;
            $adj->running_chart_id = $sepChart->id;
            $adj->business_date = '2026-09-10';
            $adj->adjustment_type = AgreementAdjustmentType::DebitNote;
            $adj->category = AgreementAdjustmentCategory::TollPass;
            $adj->status = AgreementAdjustmentStatus::Authorized;
            $adj->amount = '500.000000';
            $adj->original_amount = '500.000000';
            $adj->tax_amount = '0.000000';
            $adj->reason = 'Sep trip allowance';
            $adj->actor_id = $context->actorId;
            $adj->authorized_by_user_id = $context->actorId;
            $adj->authorized_at = now();
            $adj->row_version = 1;
            $adj->save();

            // Owner reimbursement linked to octChart (with earlier Sept expense_date) must NOT block Sept owner cycle
            $expenseSvc = app(RentalExpenseService::class);
            $octExpense = $expenseSvc->create([
                'vehicle_id' => $ownAg->vehicle_id,
                'vehicle_use_id' => $use->id,
                'running_chart_id' => $octChart->id,
                'expense_type' => RentalExpenseType::Toll->value,
                'paid_by' => RentalExpensePaidBy::Owner->value,
                'expense_date' => '2026-09-28',
                'currency_id' => $ownAg->currency_id,
                'net_amount' => '300.000000',
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);
            $octExpense = $expenseSvc->transition($octExpense, RentalExpenseStatus::Submitted, $octExpense->row_version, $context->actorId);
            $octExpense = $expenseSvc->transition($octExpense, RentalExpenseStatus::Approved, $octExpense->row_version, $context->actorId);
            $expenseSvc->transition($octExpense, RentalExpenseStatus::Allocated, $octExpense->row_version, $context->actorId, [[
                'allocation_type' => RentalExpenseAllocationType::OwnerReimbursement->value,
                'target_owner_agreement_id' => $ownAg->id,
                'net_amount' => '300.000000',
            ]]);

            // Owner settlement preview exposes badge counts & combined metadata
            $settlementPreview = app(OwnerSettlementBillingService::class)->previewOwnerSettlementBill($context, $ownAg->id, [
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'invoice_date' => '2026-09-30',
            ]);
            $this->assertCount(1, $settlementPreview['charts']);
            $this->assertSame(1, $settlementPreview['charts'][0]['pending_adjustments_count']);
            $this->assertSame(0, $settlementPreview['charts'][0]['pending_expenses_count']);
            $this->assertSame('combined', $settlementPreview['charts'][0]['entry_type']);
            $this->assertSame($custAg->id, $settlementPreview['charts'][0]['customer_agreement_id']);

            // Direct owner cycle covering sepChart is NOT falsely blocked by octChart's pending reimbursement
            $invoicing = app(TwoStageInvoicingService::class);
            $ownerCycle = $invoicing->createCycle(AgreementKind::Owner, $context, $ownAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'billing_mode' => 'with_running_chart',
                'issue_initial_invoice' => false,
            ]);
            $ownerCycle = $invoicing->attachRunningCharts($context, $ownerCycle->id, [$sepChart->id], $ownerCycle->row_version);
            $finalizedOwnerCycle = $invoicing->finalize($context, $ownerCycle->id, [
                'finalization_mode' => BillingFinalizationMode::ConsolidatedRevision->value,
                'invoice_date' => '2026-09-30',
            ], (int) $ownerCycle->row_version);

            $this->assertSame(BillingCycleStatus::Finalized, $finalizedOwnerCycle->status);
            $this->assertSame('10500.000000', $finalizedOwnerCycle->finalInvoice->grand_total);
        });
    }
}
