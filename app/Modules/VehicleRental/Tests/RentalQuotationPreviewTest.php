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
use Modules\Core\Services\DecimalMath;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Tax\Services\TaxMasterDataService;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementAdjustmentCategory;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\DriverIdentitySource;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RunningChartService;
use Modules\VehicleRental\Services\TwoStageInvoicingService;
use Modules\VehicleRental\Services\VehicleUseService;
use Tests\TestCase;

class RentalQuotationPreviewTest extends TestCase
{
    use BuildsRentalFixture;
    use RefreshDatabase;

    public function test_customer_quotation_preview_returns_accurate_calculations_and_zero_db_rows_persisted(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(
            array_keys(RentalAuthorization::descriptions()),
            [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]
        );

        $agreementId = null;
        $currencyCode = null;
        $invoicesBefore = 0;
        $invoiceLinesBefore = 0;
        $cyclesBefore = 0;
        $cycleItemsBefore = 0;
        $cycleChartsBefore = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, &$agreementId, &$currencyCode, &$invoicesBefore, &$invoiceLinesBefore, &$cyclesBefore, &$cycleItemsBefore, &$cycleChartsBefore): void {
            $customerData['starts_on'] = '2026-09-01';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms'] = [
                'base_rate' => '60000.000000',
                'included_km' => '100.000000',
                'excess_km_rate' => '50.000000',
                'normal_ot_rate' => '300.000000',
                'double_ot_rate' => '400.000000',
                'triple_ot_rate' => '600.000000',
                'night_out_rate' => '1500.000000',
            ];

            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $agreements->change(AgreementKind::Customer, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);
            $agreementId = $agreement->id;
            $currencyCode = $agreement->currency_code_snapshot;

            $invoicesBefore = DB::table('invoices')->count();
            $invoiceLinesBefore = DB::table('invoice_lines')->count();
            $cyclesBefore = DB::table('vehicle_rental_billing_cycles')->count();
            $cycleItemsBefore = DB::table('vehicle_rental_billing_cycle_items')->count();
            $cycleChartsBefore = DB::table('vehicle_rental_billing_cycle_charts')->count();
        });

        $payload = [
            'agreement_id' => $agreementId,
            'period_from' => '2026-09-01',
            'period_until' => '2026-09-30',
            'custody_days' => 30,
            'excess_km' => '50.000000',
            'normal_ot_hours' => '10.000000',
            'double_ot_hours' => '5.000000',
            'triple_ot_hours' => '2.000000',
            'night_outs' => 3,
            'tolls_amount' => '1200.000000',
            'additions' => [
                ['description' => 'Airport Surcharge', 'amount' => '2500.000000'],
            ],
            'deductions' => [
                ['description' => 'Early Booking Discount', 'amount' => '3000.000000'],
            ],
            'tax_rate' => '10.000000',
        ];

        // Call HTTP endpoint outside withTenantExecutionContext
        $response = $this->postJson('/api/v1/vehicle-rental/billing/quotation-preview', $payload);

        $response->assertOk()
            ->assertJsonPath('data.currency_code', $currencyCode)
            ->assertJsonPath('data.agreement.billing_basis', $customerData['basis']);
        $data = $response->json('data');

        $this->assertNotNull($data);
        $this->assertTrue($data['is_preview']);
        $this->assertFalse($data['persisted']);
        $this->assertStringStartsWith('QUOT-', $data['quotation_number']);
        $math = app(DecimalMath::class);
        foreach ($data['lines'] as $line) {
            $this->assertSame($line['line_total'], $math->sub($math->mul($line['quantity'], $line['unit_price']), $line['discount_amount']));
        }

        $breakdown = $data['breakdown'] ?? $data['financial_breakdown'];
        $this->assertEqualsWithDelta(60000.0, (float) ($breakdown['base_rent_amount'] ?? $breakdown['base_rent']), 0.01);
        $this->assertEqualsWithDelta(2500.0, (float) ($breakdown['excess_km_amount'] ?? $breakdown['excess_km']), 0.01); // 50 km * 50
        $this->assertEqualsWithDelta(3000.0, (float) $breakdown['normal_ot_amount'], 0.01); // 10 hrs * 300
        $this->assertEqualsWithDelta(2000.0, (float) $breakdown['double_ot_amount'], 0.01); // 5 hrs * 400
        $this->assertEqualsWithDelta(1200.0, (float) $breakdown['triple_ot_amount'], 0.01); // 2 hrs * 600
        $this->assertEqualsWithDelta(6200.0, (float) ($breakdown['overtime_amount'] ?? $breakdown['overtime']), 0.01); // 3000 + 2000 + 1200
        $this->assertEqualsWithDelta(4500.0, (float) ($breakdown['night_out_amount'] ?? $breakdown['night_out']), 0.01); // 3 * 1500
        $this->assertEqualsWithDelta(1200.0, (float) ($breakdown['tolls_amount'] ?? $breakdown['tolls']), 0.01);
        $this->assertEqualsWithDelta(2500.0, (float) ($breakdown['additions_amount'] ?? $breakdown['additions']), 0.01);
        $this->assertEqualsWithDelta(3000.0, (float) ($breakdown['deductions_amount'] ?? $breakdown['deductions']), 0.01);

        // Gross = 60000 + 2500 + 6200 + 4500 + 1200 + 2500 = 76900
        // Net Subtotal = 76900 - 3000 = 73900
        $this->assertEqualsWithDelta(73900.0, (float) $breakdown['net_subtotal'], 0.01);
        // Tax (10%) = 7390
        $this->assertEqualsWithDelta(7390.0, (float) $breakdown['tax_amount'], 0.01);
        // Grand Total = 73900 + 7390 = 81290
        $this->assertEqualsWithDelta(81290.0, (float) $breakdown['grand_total'], 0.01);

        // CRITICAL VERIFICATION: Zero rows persisted in the database!
        $this->assertSame($invoicesBefore, DB::table('invoices')->count(), 'Invoices count must not change on preview');
        $this->assertSame($invoiceLinesBefore, DB::table('invoice_lines')->count(), 'Invoice lines count must not change on preview');
        $this->assertSame($cyclesBefore, DB::table('vehicle_rental_billing_cycles')->count(), 'Billing cycles count must not change on preview');
        $this->assertSame($cycleItemsBefore, DB::table('vehicle_rental_billing_cycle_items')->count(), 'Billing cycle items count must not change on preview');
        $this->assertSame($cycleChartsBefore, DB::table('vehicle_rental_billing_cycle_charts')->count(), 'Billing cycle charts count must not change on preview');
    }

    public function test_owner_bill_preview_simulates_settlement_and_persists_zero_db_rows(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(
            array_keys(RentalAuthorization::descriptions()),
            [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]
        );

        $ownerAgId = null;
        $invoicesBefore = 0;
        $invoiceLinesBefore = 0;
        $cyclesBefore = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $ownerData, &$ownerAgId, &$invoicesBefore, &$invoiceLinesBefore, &$cyclesBefore): void {
            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerData['terms'] = [
                'base_rate' => '50000.000000',
            ];

            $agreements = app(AgreementService::class);
            $agreement = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $agreements->change(AgreementKind::Owner, $context, $agreement->id, $agreement->row_version, AgreementAction::Activate);
            $ownerAgId = $agreement->id;

            $invoicesBefore = DB::table('invoices')->count();
            $invoiceLinesBefore = DB::table('invoice_lines')->count();
            $cyclesBefore = DB::table('vehicle_rental_billing_cycles')->count();
        });

        $payload = [
            'owner_agreement_id' => $ownerAgId,
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
            'wht_rate' => 10,
        ];

        // Call HTTP endpoint outside withTenantExecutionContext
        $response = $this->postJson('/api/v1/vehicle-rental/billing/owner-bill-preview', $payload);

        $response->assertOk();
        $data = $response->json('data');

        $this->assertNotNull($data);
        $this->assertTrue($data['is_preview']);
        $this->assertFalse($data['persisted']);

        $breakdown = $data['breakdown'] ?? $data['financial_breakdown'];
        $this->assertEqualsWithDelta(50000.0, (float) $breakdown['gross_payable'], 0.01);
        $this->assertEqualsWithDelta(5000.0, (float) $breakdown['wht_amount'], 0.01); // 10% statutory WHT
        $this->assertEqualsWithDelta(45000.0, (float) $breakdown['net_payable'], 0.01);

        // CRITICAL VERIFICATION: Zero rows persisted!
        $this->assertSame($invoicesBefore, DB::table('invoices')->count(), 'Invoices count must not change on owner bill preview');
        $this->assertSame($invoiceLinesBefore, DB::table('invoice_lines')->count(), 'Invoice lines count must not change on owner bill preview');
        $this->assertSame($cyclesBefore, DB::table('vehicle_rental_billing_cycles')->count(), 'Billing cycles count must not change on owner bill preview');
    }

    public function test_customer_quotation_preview_uses_tax_module_and_includes_queued_adjustments_recoveries_and_drivers(): void
    {
        [$context, $customerData, $ownerData] = $this->loginFixture(
            array_keys(RentalAuthorization::descriptions()),
            [TenantFeature::VEHICLE_RENTAL, TenantFeature::INVOICE]
        );

        $agreementId = 0;
        $cycleId = 0;
        $invoicesBefore = 0;

        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customerData, $ownerData, &$agreementId, &$cycleId, &$invoicesBefore): void {
            $taxes = app(TaxMasterDataService::class);
            $tax = $taxes->saveTax([
                'tenant_id' => $context->tenantId,
                'organization_unit_id' => $context->organizationUnitId,
                'code' => 'QUOT-VAT',
                'name' => 'Quotation VAT 15%',
                'tax_type' => 'VAT',
                'calculation_method' => 'exclusive',
                'payable' => true,
                'active' => true,
            ]);
            $taxes->saveRate($tax, ['rate' => '15', 'effective_from' => '2026-01-01', 'effective_to' => null, 'active' => true]);
            $taxes->saveGroup([
                'tenant_id' => $context->tenantId,
                'organization_unit_id' => $context->organizationUnitId,
                'code' => 'QUOT-VAT-DEFAULT',
                'name' => 'Quotation VAT Default',
                'is_default' => true,
                'active' => true,
            ], [['tax_id' => $tax->id, 'sequence' => 1, 'active' => true]]);

            $agreements = app(AgreementService::class);
            $customerData['starts_on'] = '2026-09-01';
            $customerData['ends_on'] = '2026-09-30';
            $customerData['agreed_on'] = '2026-09-01';
            $customerData['terms'] = [
                'base_rate' => '20000.000000',
                'included_km' => '100.000000',
                'excess_km_rate' => '50.000000',
            ];
            $custAg = $agreements->create(AgreementKind::Customer, $context, $customerData);
            $custAg = $agreements->change(AgreementKind::Customer, $context, $custAg->id, (int) $custAg->row_version, AgreementAction::Activate);
            $agreementId = $custAg->id;

            $ownerData['starts_on'] = '2026-09-01';
            $ownerData['ends_on'] = '2026-09-30';
            $ownerData['agreed_on'] = '2026-09-01';
            $ownerAg = $agreements->create(AgreementKind::Owner, $context, $ownerData);
            $ownerAg = $agreements->change(AgreementKind::Owner, $context, $ownerAg->id, (int) $ownerAg->row_version, AgreementAction::Activate);

            $uses = app(VehicleUseService::class);
            $use = $uses->plan($context, $custAg->id, (int) $custAg->row_version, [
                'vehicle_id' => $ownerAg->vehicle_id,
                'owner_agreement_id' => $ownerAg->id,
                'starts_at' => '2026-09-01T08:00:00+00:00',
                'ends_at' => '2026-09-30T18:00:00+00:00',
            ]);
            $use = $uses->transition($context, $use->id, (int) $use->row_version, VehicleUseAction::Handover, [
                'occurred_at' => '2026-09-01T08:00:00+00:00',
                'odometer' => '1000.000000',
                'reason' => 'Handover',
            ]);

            $charts = app(RunningChartService::class);
            $chart = $charts->create($context, $use->id, (int) $use->row_version, [
                'reference' => 'RC-QUOT-01',
                'starts_at' => '2026-09-05T08:00:00+00:00',
                'ends_at' => '2026-09-05T17:00:00+00:00',
                'start_odometer' => '1000.000000',
                'end_odometer' => '1140.000000',
                'commercial_km' => '140.000000',
                'driver_identity_source' => DriverIdentitySource::External->value,
                'driver_name_snapshot' => 'Nimal Perera',
                'driver_reference_snapshot' => 'DRV-QUOT-1',
            ]);
            $chart = $charts->change($context, $chart->id, (int) $chart->row_version, RunningChartAction::Finalize, ['reason' => 'Finalized']);

            // Confirmed customer expense recovery (1000 + 200 markup = 1200)
            $expense = new RentalExpense;
            $expense->tenant_id = $context->tenantId;
            $expense->organization_unit_id = $context->organizationUnitId;
            $expense->expense_number = 'EXP-QUOT-01';
            $expense->expense_type = RentalExpenseType::Toll;
            $expense->status = RentalExpenseStatus::Allocated;
            $expense->vehicle_id = $ownerAg->vehicle_id;
            $expense->vehicle_label_snapshot = 'CAR-QUOT';
            $expense->fingerprint = 'FP-QUOT-01';
            $expense->expense_date = '2026-09-12';
            $expense->currency_id = $custAg->currency_id;
            $expense->currency_code_snapshot = $custAg->currency_code_snapshot;
            $expense->gross_amount = '1000.000000';
            $expense->tax_amount = '0.000000';
            $expense->net_amount = '1000.000000';
            $expense->description = 'Expressway toll recovery';
            $expense->created_by = $context->actorId;
            $expense->save();

            $alloc = new RentalExpenseAllocation;
            $alloc->tenant_id = $context->tenantId;
            $alloc->organization_unit_id = $context->organizationUnitId;
            $alloc->expense_id = $expense->id;
            $alloc->sequence = 1;
            $alloc->allocation_type = RentalExpenseAllocationType::CustomerRecovery;
            $alloc->target_customer_agreement_id = $custAg->id;
            $alloc->net_amount = '1000.000000';
            $alloc->markup_amount = '200.000000';
            $alloc->total_amount = '1200.000000';
            $alloc->status = RentalExpenseAllocationStatus::Confirmed;
            $alloc->save();

            $billing = app(TwoStageInvoicingService::class);
            $cycle = $billing->createCycle(AgreementKind::Customer, $context, $custAg->id, [
                'period_from' => '2026-09-01',
                'period_until' => '2026-09-30',
                'billing_mode' => 'with_running_chart',
                'finalization_mode' => 'consolidated_revision',
                'issue_initial_invoice' => false,
            ]);
            $billing->attachRunningCharts($context, $cycle->id, [$chart->id], (int) $cycle->row_version);
            $cycleId = $cycle->id;

            $invoicesBefore = DB::table('invoices')->count();
        });

        // Queued authorized adjustments via HTTP API: +800 debit, -3000 credit
        $this->postJson('/api/v1/vehicle-rental/adjustments', [
            'customer_agreement_id' => $agreementId,
            'adjustment_type' => AgreementAdjustmentType::DebitNote->value,
            'category' => AgreementAdjustmentCategory::Other->value,
            'amount' => '800.000000',
            'reason' => 'Airport waiting surcharge',
        ])->assertCreated();
        $this->postJson('/api/v1/vehicle-rental/adjustments', [
            'customer_agreement_id' => $agreementId,
            'adjustment_type' => AgreementAdjustmentType::CreditNote->value,
            'category' => AgreementAdjustmentCategory::DowntimeCompensation->value,
            'amount' => '3000.000000',
            'reason' => 'Service downtime rebate',
        ])->assertCreated();

        // 1. Agreement-based preview without manual tax_rate or tolls_amount
        // Base 20000 + Excess KM (40 * 50 = 2000) + Recovery 1200 + Debit 800 = 24000 gross
        // Less Credit 3000 discount = 21000 net; 15% Tax = 3150; Grand Total = 24150
        $resAgreement = $this->postJson('/api/v1/vehicle-rental/billing/quotation-preview', [
            'agreement_id' => $agreementId,
            'period_from' => '2026-09-01',
            'period_until' => '2026-09-30',
        ])->assertOk();

        $agData = $resAgreement->json('data');
        $this->assertSame(['Nimal Perera'], $agData['telematics']['assigned_drivers']);
        $this->assertSame('0.000000', $agData['financial_breakdown']['tolls_amount']);
        $this->assertEqualsWithDelta(24000.0, (float) $agData['financial_breakdown']['gross_subtotal'], 0.01);
        $this->assertEqualsWithDelta(3000.0, (float) $agData['financial_breakdown']['discount_total'], 0.01);
        $this->assertEqualsWithDelta(21000.0, (float) $agData['financial_breakdown']['net_subtotal'], 0.01);
        $this->assertSame('15', $agData['financial_breakdown']['tax_rate']);
        $this->assertEqualsWithDelta(3150.0, (float) $agData['financial_breakdown']['tax_amount'], 0.01);
        $this->assertEqualsWithDelta(24150.0, (float) $agData['financial_breakdown']['grand_total'], 0.01);
        foreach ($agData['lines'] as $line) {
            $this->assertGreaterThanOrEqual(0.0, (float) $line['unit_price']);
        }

        // 2. Unfinalized cycle-based preview computes identical Tax Module totals and coherent gross/discount/net
        $resCycle = $this->postJson('/api/v1/vehicle-rental/billing/quotation-preview', [
            'billing_cycle_id' => $cycleId,
        ])->assertOk();

        $cyData = $resCycle->json('data');
        $this->assertSame(['Nimal Perera'], $cyData['telematics']['assigned_drivers']);
        $this->assertEqualsWithDelta(24000.0, (float) $cyData['financial_breakdown']['gross_subtotal'], 0.01);
        $this->assertEqualsWithDelta(3000.0, (float) $cyData['financial_breakdown']['discount_total'], 0.01);
        $this->assertEqualsWithDelta(21000.0, (float) $cyData['financial_breakdown']['net_subtotal'], 0.01);
        $this->assertSame('15', $cyData['financial_breakdown']['tax_rate']);
        $this->assertEqualsWithDelta(3150.0, (float) $cyData['financial_breakdown']['tax_amount'], 0.01);
        $this->assertEqualsWithDelta(24150.0, (float) $cyData['financial_breakdown']['grand_total'], 0.01);

        $this->assertSame($invoicesBefore, DB::table('invoices')->count());
    }
}
