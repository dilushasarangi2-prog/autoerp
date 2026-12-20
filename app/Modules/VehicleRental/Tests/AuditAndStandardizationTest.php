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

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementAdjustmentCategory;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\BaseRentPolicy;
use Modules\VehicleRental\Enums\BillingCycleItemCategory;
use Modules\VehicleRental\Enums\BillingCycleItemType;
use Modules\VehicleRental\Enums\BillingCycleMode;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpensePaidBy;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\VehicleUse;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\BaseRentPreview;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalBillingDocumentService;
use Modules\VehicleRental\Services\RentalDriverPricing;
use Modules\VehicleRental\Services\RentalExpenseService;
use Modules\VehicleRental\Services\RunningChartService;
use Modules\VehicleRental\Services\TwoStageInvoicingService;
use Modules\VehicleRental\Services\VehicleUseService;
use Tests\Support\FinancePostingFixture;
use Tests\TestCase;

final class AuditAndStandardizationTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    private const ROOT = '/api/v1/vehicle-rental';

    public function test_auto_billing_mode_handles_agreements_with_and_without_running_charts_and_forwards_notes(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(array_merge(
            array_keys(RentalAuthorization::descriptions()),
            [InvoicePermission::VIEW, InvoicePermission::APPROVE, InvoicePermission::POST],
        ), [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);

        $custAgId = 0;
        $ownAgId = 0;
        $useId = 0;
        $vehicleId = (int) $ownerData['vehicle_id'];

        $this->withTenantExecutionContext($context->tenantId, function () use (
            $context,
            $customerData,
            $ownerData,
            $vehicleId,
            &$custAgId,
            &$ownAgId,
            &$useId,
        ): void {
            FinancePostingFixture::seedRentalInvoiceProfiles($context->tenantId, $context->organizationUnitId);

            $agreements = app(AgreementService::class);
            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-10-31';
            $customerData['driver_mode'] = 'with_driver';
            $customerData['terms'] = [
                'base_rate' => '60000.000000',
                'driver_rate' => '15000.000000',
                'included_km' => '100',
                'excess_km_rate' => '50.000000',
            ];
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $custAgId = $custAg->id;

            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-10-31';
            $ownerData['terms'] = ['base_rate' => '35000.000000'];
            $ownAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownAg = $agreements->change(AgreementKind::Owner, $context, $ownAg->id, $ownAg->row_version, AgreementAction::Activate);
            $ownAgId = $ownAg->id;

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $custAgId, $custAg->row_version, [
                'vehicle_id' => $vehicleId,
                'owner_agreement_id' => $ownAgId,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-10-31T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '1000',
                'reason' => 'Handover',
            ]);
            $useId = $use->id;
        });

        // Create cycle with auto mode when NO running charts exist -> stays WithoutRunningChart
        $createRes = $this->postJson(self::ROOT."/customer/agreements/{$custAgId}/billing-cycles", [
            'period_from' => '2026-09-01',
            'period_until' => '2026-09-30',
            'billing_mode' => 'auto',
            'finalization_mode' => 'consolidated_revision',
            'issue_initial_invoice' => false,
            'notes' => 'Consolidated September agreement billing',
        ])->assertCreated();

        $cycleId = (int) $createRes->json('data.id');
        $this->assertSame(BillingCycleMode::WithoutRunningChart->value, $createRes->json('data.billing_mode'));
        $this->assertSame(BillingCycleStatus::Draft->value, $createRes->json('data.status'));

        // Queue a paired 'both' adjustment WITHOUT running charts via API (M4)
        $this->postJson(self::ROOT.'/adjustments', [
            'party_scope' => 'both',
            'customer_agreement_id' => $custAgId,
            'owner_agreement_id' => $ownAgId,
            'business_date' => '2026-09-12',
            'customer' => [
                'adjustment_type' => AgreementAdjustmentType::DebitNote->value,
                'category' => AgreementAdjustmentCategory::Parking->value,
                'amount' => '1200.00',
                'reason' => 'Airport parking recovery without chart',
            ],
            'owner' => [
                'adjustment_type' => AgreementAdjustmentType::DebitNote->value,
                'category' => AgreementAdjustmentCategory::Parking->value,
                'amount' => '1000.00',
                'reason' => 'Airport parking owner reimbursement without chart',
            ],
        ])->assertCreated();

        // Record a confirmed CustomerRecovery expense WITHOUT a running chart (M4)
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $custAgId, $useId, $vehicleId, $customerData): void {
            $expenses = app(RentalExpenseService::class);
            $exp = $expenses->create([
                'vehicle_id' => $vehicleId,
                'vehicle_use_id' => $useId,
                'customer_agreement_id' => $custAgId,
                'expense_type' => RentalExpenseType::Toll->value,
                'paid_by' => RentalExpensePaidBy::Company->value,
                'expense_date' => '2026-09-14',
                'currency_id' => (int) $customerData['currency_id'],
                'net_amount' => '500.00',
                'tax_amount' => '50.00',
            ], $context->tenantId, $context->organizationUnitId, $context->actorId);
            $exp = $expenses->transition($exp, RentalExpenseStatus::Submitted, $exp->row_version, $context->actorId);
            $exp = $expenses->transition($exp, RentalExpenseStatus::Approved, $exp->row_version, $context->actorId);
            $expenses->transition($exp, RentalExpenseStatus::Allocated, $exp->row_version, $context->actorId, [[
                'allocation_type' => RentalExpenseAllocationType::CustomerRecovery->value,
                'target_customer_agreement_id' => $custAgId,
                'target_vehicle_use_id' => $useId,
                'net_amount' => '500.00',
                'tax_amount' => '50.00',
                'markup_amount' => '100.00',
            ]]);
        });

        // Confirm preview exposes paired_agreements and expense_allocations even with 0 charts (M4)
        $previewRes = $this->postJson(self::ROOT."/billing-cycles/{$cycleId}/preview", [
            'finalization_mode' => 'consolidated_revision',
            'invoice_date' => '2026-09-30',
            'notes' => 'Updated final invoice instruction',
        ])->assertOk();
        $this->assertSame($ownAgId, $previewRes->json('data.paired_agreements.0.id'));
        $this->assertSame('600.000000', $previewRes->json('data.expense_allocations.0.recoverable_amount'));
        $this->assertFalse($previewRes->json('data.has_running_charts'));
        $this->assertStringContainsString(
            'Consolidated September agreement billing',
            (string) $previewRes->json('data.document_preview.notes'),
        );
        $this->assertStringContainsString(
            'Updated final invoice instruction',
            (string) $previewRes->json('data.document_preview.notes'),
        );

        // Finalize 0-chart cycle cleanly with forwarded notes (H1 + M1)
        $finalizeRes = $this->postJson(self::ROOT."/billing-cycles/{$cycleId}/finalize", [
            'expected_version' => (int) $createRes->json('data.row_version'),
            'finalization_mode' => 'consolidated_revision',
            'invoice_date' => '2026-09-30',
            'notes' => 'Updated final invoice instruction',
            'preview_token' => $previewRes->json('data.preview_token'),
            'document_preview_token' => $previewRes->json('data.document_preview_token'),
        ])->assertOk();

        $this->assertSame(BillingCycleStatus::Finalized->value, $finalizeRes->json('data.status'));
        $invoiceNotes = (string) DB::table('invoices')->where('id', $finalizeRes->json('data.final_invoice_id'))->value('notes');
        $this->assertStringContainsString('Consolidated September agreement billing', $invoiceNotes);
        $this->assertStringContainsString('Updated final invoice instruction', $invoiceNotes);

        // Also verify Owner Settlement Preview exposes paired_agreements without charts (M4) and forwards notes to document_preview
        $ownerPreviewRes = $this->postJson(self::ROOT.'/billing/owner-bill-preview', [
            'owner_agreement_id' => $ownAgId,
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
            'notes' => 'Owner bill September instruction',
        ])->assertOk();
        $this->assertSame($custAgId, $ownerPreviewRes->json('data.paired_agreements.0.id'));
        $this->assertSame('Owner bill September instruction', $ownerPreviewRes->json('data.document_preview.notes'));

        // Now create a running chart in October and verify auto-detection + detaching back to empty switches modes cleanly (H1)
        $chartId = 0;
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $useId, &$chartId): void {
            $useVersion = (int) DB::table('vehicle_rental_uses')->where('id', $useId)->value('row_version');
            $charts = app(RunningChartService::class);
            $chart = $charts->create($context, $useId, $useVersion, [
                'reference' => 'RC-AUTO-OCT-01',
                'entry_type' => RunningChartEntryType::Combined->value,
                'starts_at' => '2026-10-05T08:00:00+00:00',
                'ends_at' => '2026-10-05T18:00:00+00:00',
                'start_odometer' => '1000',
                'end_odometer' => '1160',
                'commercial_km' => '160',
            ]);
            $chart = $charts->change($context, $chart->id, $chart->row_version, RunningChartAction::Finalize, [], 'OK');
            $chartId = $chart->id;
        });

        $octCycleRes = $this->postJson(self::ROOT."/customer/agreements/{$custAgId}/billing-cycles", [
            'period_from' => '2026-10-01',
            'period_until' => '2026-10-31',
            'billing_mode' => 'auto',
            'finalization_mode' => 'consolidated_revision',
            'issue_initial_invoice' => true,
            'invoice_date' => '2026-10-01',
            'notes' => 'October provisional note',
        ])->assertCreated();

        $this->assertSame(BillingCycleMode::WithRunningChart->value, $octCycleRes->json('data.billing_mode'));
        $this->assertSame(BillingCycleStatus::Stage2Attached->value, $octCycleRes->json('data.status'));
        $this->assertCount(1, $octCycleRes->json('data.charts'));
        $this->assertStringContainsString(
            'October provisional note',
            (string) DB::table('invoices')->where('id', $octCycleRes->json('data.initial_invoice_id'))->value('notes'),
        );

        // Detaching all charts switches cycle cleanly back to WithoutRunningChart (H1)
        $octCycleId = (int) $octCycleRes->json('data.id');
        $detachedRes = $this->postJson(self::ROOT."/billing-cycles/{$octCycleId}/charts", [
            'expected_version' => (int) $octCycleRes->json('data.row_version'),
            'chart_ids' => [],
        ])->assertOk();
        $this->assertSame(BillingCycleMode::WithoutRunningChart->value, $detachedRes->json('data.billing_mode'));
        $this->assertSame(BillingCycleStatus::Stage1Generated->value, $detachedRes->json('data.status'));
        $this->assertSame('0.000000', $detachedRes->json('data.excess_km_amount'));
        $this->assertNotEmpty($detachedRes->json('data.items'));
        $this->assertNotSame(0, $chartId);

        // Early-returned VehicleUse (returned in Sept even with Oct ends_at) must not show as paired in Oct
        $earlyOwnAgId = 0;
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $custAgId, $ownerData, &$earlyOwnAgId): void {
            $secondVehicle = DB::table('vehicles')->insertGetId([
                'tenant_id' => $context->tenantId,
                'vehicle_number' => 'VEH-EARLY-01',
                'registration_number' => 'CAR-EARLY-01',
                'status' => 'active',
            ]);
            $agreements = app(AgreementService::class);
            $custAg = CustomerAgreement::query()->findOrFail($custAgId);
            $earlyOwnerData = array_replace($ownerData, [
                'reference' => 'AG-OWN-EARLY-01',
                'vehicle_id' => $secondVehicle,
                'starts_on' => '2026-09-01',
                'ends_on' => '2026-10-31',
                'terms' => ['base_rate' => '30000.000000'],
            ]);
            $earlyOwn = $agreements->create(AgreementKind::Owner, $context, $earlyOwnerData);
            $earlyOwn = $agreements->change(AgreementKind::Owner, $context, $earlyOwn->id, $earlyOwn->row_version, AgreementAction::Activate);
            $earlyOwnAgId = $earlyOwn->id;

            $uses = app(VehicleUseService::class);
            $earlyUse = $uses->plan($context, $custAgId, $custAg->row_version, [
                'vehicle_id' => $secondVehicle,
                'owner_agreement_id' => $earlyOwnAgId,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-10-31T18:00:00+00:00',
            ]);
            $earlyUse = $uses->transition($context, $earlyUse->id, $earlyUse->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '500',
                'reason' => 'Handover',
            ]);
            $uses->transition($context, $earlyUse->id, $earlyUse->row_version, VehicleUseAction::ReturnVehicle, [
                'occurred_at' => '2026-09-25T18:00:00+00:00',
                'odometer' => '900',
                'reason' => 'Early return in September',
            ]);
        });
        $octOwnerPreview = $this->postJson(self::ROOT.'/billing/owner-bill-preview', [
            'owner_agreement_id' => $earlyOwnAgId,
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-31',
        ])->assertOk();
        $this->assertSame([], $octOwnerPreview->json('data.paired_agreements'));
        $this->withTenantExecutionContext($context->tenantId, function () use ($earlyOwnAgId): void {
            $this->assertTrue(VehicleUse::query()->where('owner_agreement_id', $earlyOwnAgId)->exists());
        });
    }

    public function test_employee_display_name_resolution_and_adj_prefix_search_and_statement_deduction(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(array_merge(
            array_keys(RentalAuthorization::descriptions()),
            [InvoicePermission::VIEW, InvoicePermission::APPROVE, InvoicePermission::POST],
        ), [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);

        $employeeId = DB::table('hr_employees')->insertGetId([
            'tenant_id' => $context->tenantId,
            'organization_unit_id' => $context->organizationUnitId,
            'employee_number' => 'EMP-901',
            'first_name' => 'Kamal',
            'last_name' => 'Perera',
            'display_name' => 'Kamal Perera',
            'status' => 'active',
            'row_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $custAgId = 0;
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$custAgId): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-09-30';
            $customerData['terms'] = ['base_rate' => '30000.000000'];
            $agreements = app(AgreementService::class);
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $custAgId = $custAg->id;
        });

        // Adjustment with driver_employee_id (H2) & ADJ- prefix search (L1)
        $adjRes = $this->postJson(self::ROOT.'/adjustments', [
            'customer_agreement_id' => $custAgId,
            'driver_employee_id' => $employeeId,
            'adjustment_type' => AgreementAdjustmentType::CreditNote->value,
            'category' => AgreementAdjustmentCategory::DriverAllowance->value,
            'amount' => '1500.00',
            'reason' => 'Driver allowance rebate',
        ])->assertCreated();

        $this->assertSame('Kamal Perera', $adjRes->json('data.driver_employee.name'));
        $adjRef = (string) $adjRes->json('data.reference');
        $this->assertStringStartsWith('ADJ-', $adjRef);

        $searchRes = $this->getJson(self::ROOT.'/adjustments?search='.urlencode($adjRef))->assertOk();
        $this->assertCount(1, $searchRes->json('data'));
        $this->assertSame((int) $adjRes->json('data.id'), $searchRes->json('data.0.id'));

        // Expense with employee_id resolves display_name (H2)
        $expRes = $this->postJson(self::ROOT.'/expenses', [
            'vehicle_id' => (int) $ownerData['vehicle_id'],
            'customer_agreement_id' => $custAgId,
            'employee_id' => $employeeId,
            'expense_type' => RentalExpenseType::Fuel->value,
            'paid_by' => RentalExpensePaidBy::DriverEmployee->value,
            'expense_date' => '2026-09-10',
            'currency_id' => (int) $customerData['currency_id'],
            'net_amount' => '2500.00',
            'tax_amount' => '0.00',
        ])->assertCreated();
        $this->assertSame('Kamal Perera', $expRes->json('data.employee.name'));

        // M5: DriverAllowance Credit Note (Deduction) must NOT inflate statement driver_amount
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $custAgId): void {
            $invoicing = app(TwoStageInvoicingService::class);
            $cycle = $invoicing->createCycle(AgreementKind::Customer, $context, $custAgId, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'billing_mode' => 'without_running_chart',
            ]);
            $invoicing->addItem($context, $cycle->id, [
                'item_type' => BillingCycleItemType::Deduction->value,
                'category' => BillingCycleItemCategory::DriverAllowance->value,
                'description' => 'Driver allowance credit deduction',
                'quantity' => '1.000000',
                'unit_rate' => '1500.000000',
            ], (int) $cycle->row_version);

            $statement = $invoicing->getCycleStatementData($context, $cycle->id);
            $this->assertSame('0.000000', $statement['financials']['driver_amount']);
            $this->assertSame('1500.000000', $statement['financials']['deductions_amount']);
        });
    }

    public function test_rental_driver_pricing_matches_base_rent_anniversary_proration_and_preview_fixes(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(null, [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]);

        $custAgId = 0;
        $ownAgId = 0;
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData, &$custAgId, &$ownAgId): void {
            $agreements = app(AgreementService::class);
            $customerData['starts_on'] = '2026-09-15';
            $customerData['ends_on'] = '2026-11-14';
            $customerData['driver_mode'] = 'with_driver';
            $customerData['terms'] = [
                'base_rate' => '30000.000000',
                'driver_rate' => '30000.000000',
            ];
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, $custAg->row_version, AgreementAction::Activate);
            $custAgId = $custAg->id;

            $secondVehicle = DB::table('vehicles')->insertGetId([
                'tenant_id' => $context->tenantId,
                'vehicle_number' => 'VEH-2222',
                'registration_number' => 'CAB-2222',
                'status' => 'active',
            ]);
            $ownerData['starts_on'] = '2026-09-15';
            $ownerData['ends_on'] = '2026-11-14';
            $ownAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownAg = $agreements->change(AgreementKind::Owner, $context, $ownAg->id, $ownAg->row_version, AgreementAction::Activate);
            $ownAgId = $ownAg->id;

            $ownAg2Data = array_replace($ownerData, [
                'reference' => 'AG-OWN-2222',
                'vehicle_id' => $secondVehicle,
                'starts_on' => '2026-09-15',
                'ends_on' => '2026-11-14',
            ]);
            $ownAg2 = $agreements->create(AgreementKind::Owner, $context, $ownAg2Data);
            $ownAg2 = $agreements->change(AgreementKind::Owner, $context, $ownAg2->id, $ownAg2->row_version, AgreementAction::Activate);

            // M3: Mid-month anniversary proration matches BaseRentPreview exactly
            $model = CustomerAgreement::query()->findOrFail($custAgId);
            $pricing = app(RentalDriverPricing::class);
            $fullAnniversary = $pricing->forPeriod($model, CarbonImmutable::parse('2026-09-15'), CarbonImmutable::parse('2026-10-14'));
            $part1 = $pricing->forPeriod($model, CarbonImmutable::parse('2026-09-15'), CarbonImmutable::parse('2026-09-30'));
            $part2 = $pricing->forPeriod($model, CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-14'));
            $basePreviewFull = app(BaseRentPreview::class)->calculate(AgreementKind::Customer, $context, $custAgId, [
                'policy' => BaseRentPolicy::ActualCalendarDays->value,
                'from' => '2026-09-15',
                'until' => '2026-10-14',
                'expected_version' => $custAg->row_version,
            ]);
            $this->assertSame('30000.000000', $fullAnniversary['amount']);
            $this->assertSame($basePreviewFull['base_rent'], $fullAnniversary['amount']);
            $this->assertSame('30000.000000', bcadd($part1['amount'], $part2['amount'], 6));

            // L3: Multi-vehicle attribution in quotation preview
            $uses = app(VehicleUseService::class);
            $u1 = $uses->plan($context, $custAgId, $custAg->row_version, [
                'vehicle_id' => (int) $ownerData['vehicle_id'],
                'owner_agreement_id' => $ownAgId,
                'starts_at' => '2026-09-15T08:00:00+00:00',
                'ends_at' => '2026-09-22T18:00:00+00:00',
            ]);
            $u1 = $uses->transition($context, $u1->id, $u1->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-15T08:00:00+00:00',
                'odometer' => '100',
                'reason' => 'Start 1',
            ]);
            $uses->transition($context, $u1->id, $u1->row_version, VehicleUseAction::ReturnVehicle, [
                'occurred_at' => '2026-09-22T18:00:00+00:00',
                'odometer' => '500',
                'reason' => 'Return 1',
            ]);

            $u2 = $uses->plan($context, $custAgId, (int) $custAg->fresh()->row_version, [
                'vehicle_id' => $secondVehicle,
                'owner_agreement_id' => $ownAg2->id,
                'starts_at' => '2026-09-23T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $uses->transition($context, $u2->id, $u2->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-23T08:00:00+00:00',
                'odometer' => '200',
                'reason' => 'Start 2',
            ]);

            $quotation = app(RentalBillingDocumentService::class)->previewQuotation($context, [
                'customer_agreement_id' => $custAgId,
                'period_from' => '2026-09-15',
                'period_until' => '2026-09-30',
            ]);
            $this->assertStringContainsString('CAB-2222', (string) $quotation['lines'][0]['description']);
            $this->assertCount(2, $quotation['telematics']['assigned_vehicles']);
        });

        // L3: owner-bill-preview rejects end_date < start_date via request validation (422)
        $this->postJson(self::ROOT.'/billing/owner-bill-preview', [
            'owner_agreement_id' => $ownAgId,
            'start_date' => '2026-09-30',
            'end_date' => '2026-09-15',
        ])->assertStatus(422)->assertJsonValidationErrors(['end_date']);
    }
}
