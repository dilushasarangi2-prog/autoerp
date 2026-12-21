<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Payment\Models\Payment;
use Modules\Supplier\Models\Supplier;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\OwnerSettlementBillingService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Tests\Support\CurrencyFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\TestCase;

final class OwnerStatementReportTest extends TestCase
{
    use BuildsRentalFixture, RefreshDatabase;

    private const ENDPOINT = '/api/v1/vehicle-rental/reports/owner-disbursements';

    private const PERIOD = '?start_date=2026-10-01&end_date=2026-10-31';

    public function test_combined_statement_reconciles_six_vehicles_and_one_split_voucher(): void
    {
        [$context, , $input] = $this->loginFixture();
        $firstVehicle = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $input): int {
            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $payment = Payment::query()->forceCreate($scope + [
                'payment_number' => 'PAY-FLEET', 'payment_type' => 'supplier_payment',
                'direction' => 'outbound', 'party_type' => 'supplier', 'party_id' => $input['party_id'],
                'payment_date' => '2026-10-31', 'cheque_number' => 'PRIVATE-CHEQUE',
                'total_amount' => '968949', 'posting_status' => 'posted',
            ]);
            $vehicles = [
                'CAR-A' => ['100667', '14000', ['Service' => '16000', 'Two days' => '9333']],
                'CAR-B' => ['141215', '18000', ['Service' => '20785']],
                'CAR-C' => ['83000', '11000', ['Service' => '16000']],
                'CAR-D' => ['205400', '25000', ['Service' => '19600']],
                'CAR-E' => ['213667', '25000', ['Tyre' => '3000', 'One day' => '8333']],
                'CAR-F' => ['225000', '25000', []],
            ];
            foreach ($vehicles as $registration => [$net, $tax, $deductions]) {
                $vehicle = Vehicle::query()->forceCreate($scope + [
                    'vehicle_number' => $registration, 'registration_number' => $registration, 'status' => 'active',
                ]);
                $firstVehicle ??= $vehicle->id;
                $agreement = app(AgreementService::class)->create(AgreementKind::Owner, $context, [
                    'reference' => 'AGR-'.$registration, 'vehicle_id' => $vehicle->id,
                ] + $input);
                $bill = Invoice::query()->forceCreate($scope + [
                    'invoice_number' => 'BILL-'.$registration, 'direction' => 'inbound', 'party_type' => 'supplier',
                    'party_id' => $input['party_id'], 'party_code_snapshot' => 'OWN-01', 'party_name_snapshot' => 'Fleet Partner',
                    'invoice_type' => InvoiceType::Rental, 'invoice_date' => '2026-10-31', 'grand_total' => $net,
                    'currency_id' => $input['currency_id'], 'currency_code_snapshot' => 'LKR', 'status' => InvoiceStatus::Paid,
                ]);
                $bill->sources()->forceCreate($scope + [
                    'source_type' => OwnerSettlementBillingService::SOURCE_TYPE, 'source_id' => $agreement->id,
                ]);
                $bill->documentSnapshot()->forceCreate($scope + [
                    'document_kind' => 'owner_payable_voucher', 'seller_legal_name' => 'Fleet Partner', 'buyer_legal_name' => 'Rental',
                    'supply_period_start' => '2026-10-01', 'supply_period_end' => '2026-10-31',
                ]);
                foreach ($deductions + ['WHT' => $tax] as $name => $amount) {
                    $bill->adjustments()->forceCreate($scope + [
                        'name' => $name, 'adjustment_type' => $name === 'WHT' ? 'withholding' : 'discount',
                        'effect' => 'decrease', 'amount' => $amount, 'description' => 'Private review note',
                    ]);
                }
                $payment->allocations()->forceCreate($scope + [
                    'invoice_id' => $bill->id, 'invoice_number_snapshot' => $bill->invoice_number,
                    'invoice_exchange_rate_snapshot' => '1', 'invoice_total' => $net, 'invoice_balance_before' => $net,
                    'allocated_amount' => $net, 'invoice_balance_after' => '0', 'allocation_date' => '2026-10-31', 'status' => 'active',
                ]);
            }

            return $firstVehicle;
        });

        $copy = self::PERIOD.'&report_type=owner_copy&supplier_id='.$input['party_id'];
        $this->getJson(self::ENDPOINT.$copy)->assertOk()->assertJsonPath('pagination.total', 6);
        $combined = $copy.'&group_by=owner';
        $this->getJson(self::ENDPOINT.$combined)->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('tables.0.rows.1', ['2026-10-31', 'BILL-CAR-A', 'CAR-A', '2026-10-01 to 2026-10-31', '140,000.00', ''])
            ->assertJsonPath('tables.0.rows.7.5', '1,180,000.00')
            ->assertJsonPath('tables.0.rows.8', ['2026-10-31', 'PAY-FLEET', '6 vehicles', 'Settlement', '-968,949.00', ''])
            ->assertJsonPath('tables.0.rows.9.5', '-968,949.00')
            ->assertJsonPath('tables.0.rows.23.5', '-211,051.00')
            ->assertJsonPath('tables.0.rows.24.3', 'Closing balance / Settled')
            ->assertJsonPath('tables.0.rows.24.5', '0.00')
            ->assertDontSee(['PRIVATE-CHEQUE', 'Private review note']);
        $this->getJson(self::ENDPOINT.$combined.'&vehicle_id='.$firstVehicle)->assertOk()
            ->assertSee(['CAR-A', '-100,667.00', '-39,333.00'])->assertDontSee(['CAR-B', '968,949.00']);
        $review = self::PERIOD.'&report_type=balance_review&group_by=owner';
        $this->getJson(self::ENDPOINT.$review.'&balance_status=Settled')->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('tables.1.rows.0', ['OWN-01 - Fleet Partner', 'LKR', '0.00', '1180000.00', '-93051.00', '-118000.00', '0.00', '0.00', '-968949.00', '0.00', 'Settled']);
        $this->getJson(self::ENDPOINT.$review.'&balance_status=Payable')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->get(self::ENDPOINT.'/export/print'.$combined)->assertOk()
            ->assertSee(['CAR-A', 'CAR-F', 'PAY-FLEET', 'Withholding tax', 'Service', '-211,051.00', 'Settled'])
            ->assertDontSee(['PRIVATE-CHEQUE', 'Private review note']);
        $pdf = $this->get(self::ENDPOINT.'/export/pdf'.$combined)->assertOk();
        self::assertStringStartsWith('%PDF', $pdf->getContent());
        self::assertSame(1, preg_match_all('~/Type\s*/Page\b~', $pdf->getContent()));
        $this->get(self::ENDPOINT.'/export/html'.$review)->assertOk()->assertSee(['Balances by owner', '-118000.00', 'Settled']);
    }

    public function test_statement_and_review_reconcile_consolidated_deductions_and_separate_currencies(): void
    {
        [$context, , $input] = $this->loginFixture();
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $input): void {
            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $owner = app(AgreementService::class)->create(AgreementKind::Owner, $context, $input);
            $attributes = $scope + [
                'direction' => 'inbound', 'party_type' => 'supplier', 'party_id' => $input['party_id'],
                'party_code_snapshot' => 'OWN-04', 'party_name_snapshot' => 'Sample Lessor',
                'invoice_type' => InvoiceType::Rental, 'currency_id' => $input['currency_id'],
                'invoice_date' => '2026-10-31', 'status' => InvoiceStatus::Posted,
                'grand_total' => '358040', 'currency_code_snapshot' => 'LKR',
            ];
            $create = function (string $number, array $overrides = []) use ($owner, $attributes): Invoice {
                $bill = Invoice::query()->forceCreate(['invoice_number' => $number] + $overrides + $attributes);
                $bill->sources()->forceCreate([
                    'tenant_id' => $bill->tenant_id, 'organization_unit_id' => $bill->organization_unit_id,
                    'source_type' => OwnerSettlementBillingService::SOURCE_TYPE, 'source_id' => $owner->id,
                ]);

                return $bill;
            };
            $bill = $create('BILL-OCT');
            foreach ([
                ['Monthly rental', '1', 'month', '327500', '327500'],
                ['Driver overtime', '19.5', 'hrs', '1500', '29250'],
                ['Other charges', '1', null, '1840', '1840'],
            ] as $index => [$description, $quantity, $unit, $rate, $total]) {
                $bill->lines()->forceCreate($scope + [
                    'line_number' => $index + 1, 'description' => $description, 'quantity' => $quantity,
                    'unit_price' => $rate, 'line_total' => $total, 'metadata' => ['rental_unit' => $unit],
                ]);
            }
            $bill->adjustments()->forceCreate($scope + [
                'name' => 'Repair deduction', 'adjustment_type' => 'discount', 'effect' => 'decrease',
                'amount' => '550', 'description' => 'Private review note',
            ]);
            $payment = Payment::query()->forceCreate($scope + [
                'payment_number' => 'PAY-OCT', 'payment_type' => 'supplier_payment',
                'direction' => 'outbound', 'party_type' => 'supplier', 'party_id' => $input['party_id'],
                'payment_date' => '2026-10-31', 'cheque_number' => 'PRIVATE-CHEQUE',
                'total_amount' => '358040', 'posting_status' => 'posted',
            ]);
            $payment->allocations()->forceCreate($scope + [
                'invoice_id' => $bill->id, 'invoice_number_snapshot' => $bill->invoice_number,
                'invoice_exchange_rate_snapshot' => '1', 'invoice_total' => '358040',
                'invoice_balance_before' => '358040', 'allocated_amount' => '358040', 'invoice_balance_after' => '0',
                'allocation_date' => '2026-10-31', 'status' => 'active',
            ]);
            $create('PRIOR-CREDIT', [
                'invoice_type' => InvoiceType::Credit, 'invoice_date' => '2026-09-30',
                'currency_id' => CurrencyFixture::create(['decimal_places' => 3]), 'currency_code_snapshot' => 'OMR',
                'grand_total' => '10.123',
            ]);
            $create('DRAFT-BILL', ['status' => InvoiceStatus::Draft]);
            $create('FUTURE-BILL', ['invoice_date' => '2026-11-01']);
            $branch = OrganizationUnitFixture::create(['tenant_id' => $context->tenantId, 'code' => 'OTHER', 'name' => 'Another branch']);
            $create('HIDDEN-BILL', ['organization_unit_id' => $branch]);
        });

        $copy = self::PERIOD.'&report_type=owner_copy&supplier_id='.$input['party_id'];
        $this->getJson(self::ENDPOINT.$copy)->assertOk()
            ->assertJsonPath('pagination.total', 2)->assertJsonCount(1, 'tables')
            ->assertJsonPath('tables.0.rows.1.6', '358,040.00')
            ->assertJsonPath('tables.0.rows.3.3', '19.5 hrs')
            ->assertJsonPath('tables.0.rows.3.4', '1,500.00')
            ->assertJsonPath('tables.0.rows.3.5', '29,250.00')
            ->assertJsonPath('tables.0.rows.5.5', '-550.00')
            ->assertJsonPath('tables.0.rows.6.6', '-358,040.00')
            ->assertJsonPath('tables.0.rows.7.2', 'Closing balance / Settled')
            ->assertJsonPath('tables.0.rows.7.6', '0.00')
            ->assertDontSee(['PRIVATE-CHEQUE', 'Private review note', 'HIDDEN-BILL', 'DRAFT-BILL', 'FUTURE-BILL']);
        $this->getJson(self::ENDPOINT.$copy.'&page=2')->assertOk()
            ->assertJsonPath('tables.0.rows.0.6', '-10.123')
            ->assertJsonPath('tables.0.rows.1.2', 'Closing balance / Net credit');
        $this->getJson(self::ENDPOINT.$copy.'&group_by=owner&page=2')->assertOk()
            ->assertJsonPath('pagination.total', 2)->assertJsonPath('tables.0.rows.0.5', '-10.123')
            ->assertJsonPath('tables.0.rows.1.5', '-10.123');
        $this->get(self::ENDPOINT.'/export/print'.$copy.'&page=2')->assertOk()
            ->assertSee(['Sample Lessor', 'BILL-OCT', 'Repair deduction', 'PAY-OCT', 'LKR', 'OMR', '-10.123'])
            ->assertDontSee(['PRIVATE-CHEQUE', 'Private review note', 'HIDDEN-BILL', 'DRAFT-BILL', 'FUTURE-BILL']);

        $pdf = $this->get(self::ENDPOINT.'/export/pdf'.$copy)->assertOk();
        self::assertStringStartsWith('%PDF', $pdf->getContent());
        self::assertSame(2, preg_match_all('~/Type\s*/Page\b~', $pdf->getContent()));

        $review = self::PERIOD.'&report_type=balance_review';
        $this->getJson(self::ENDPOINT.$review.'&balance_status=Settled')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('tables.0.rows.0.2', 'LKR')
            ->assertJsonPath('tables.1.rows.0.8', '0.00');
        $this->getJson(self::ENDPOINT.$review)->assertOk()
            ->assertJsonCount(2, 'tables.0.rows')
            ->assertJsonPath('tables.0.rows.1.4', '-10.123');
        $this->getJson(self::ENDPOINT.$review.'&balance_status=Payable')->assertOk()->assertJsonCount(0, 'tables.0.rows');
        $this->get(self::ENDPOINT.'/export/html'.$review.'&balance_status=Net%20credit')->assertOk()
            ->assertSee(['OMR', '-10.123'])->assertDontSee('LKR');
        $this->getJson(self::ENDPOINT.$copy.'&vehicle_id=999999')->assertOk()->assertJsonCount(0, 'tables.0.rows');
        $this->getJson(self::ENDPOINT.self::PERIOD.'&report_type=owner_copy&supplier_id=999999')
            ->assertOk()->assertJsonCount(0, 'tables.0.rows');
    }

    public function test_combined_review_does_not_net_unidentified_owners_or_currencies(): void
    {
        [$context, , $input] = $this->loginFixture();
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $input): void {
            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            foreach (['A', 'B', 'C', 'D'] as $index => $code) {
                $bill = Invoice::query()->forceCreate($scope + [
                    'invoice_number' => 'OLD-'.$code, 'direction' => 'inbound', 'party_type' => 'supplier',
                    'party_id' => $index < 2 ? null : $input['party_id'], 'party_name_snapshot' => 'Legacy partner',
                    'invoice_type' => InvoiceType::Rental, 'invoice_date' => '2026-10-01', 'grand_total' => '10',
                    'currency_code_snapshot' => $index < 2 ? 'LKR' : null, 'status' => InvoiceStatus::Posted,
                ]);
                $bill->sources()->forceCreate($scope + ['source_type' => 'rental_legacy', 'source_id' => $bill->id]);
            }
        });
        $review = self::ENDPOINT.self::PERIOD.'&report_type=balance_review&group_by=owner';
        $this->getJson($review.'&balance_status=Needs%20reconciliation')->assertOk()
            ->assertJsonPath('pagination.total', 4)->assertSee(['OLD-A', 'OLD-B', 'OLD-C', 'OLD-D']);
        $this->getJson($review.'&balance_status=Payable')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson(self::ENDPOINT.self::PERIOD.'&report_type=owner_copy&group_by=owner&supplier_id='.$input['party_id'])
            ->assertOk()->assertJsonPath('pagination.total', 2)->assertSee(['Currency unresolved', 'Pending'])
            ->assertDontSee(['OLD-A', 'OLD-B']);
    }

    public function test_staff_totals_cover_every_page_and_exclude_unverified_reversals(): void
    {
        [$context, , $input] = $this->loginFixture();
        $firstOwner = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $input): int {
            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $owners = [];
            for ($i = 1; $i <= 51; $i++) {
                $code = sprintf('REVIEW-%02d', $i);
                $owner = Supplier::query()->forceCreate($scope + [
                    'supplier_number' => $code, 'code' => $code, 'name' => $code,
                    'supplier_type' => 'individual', 'status' => 'active',
                ]);
                $owners[] = $owner->id;
                $bill = Invoice::query()->forceCreate($scope + [
                    'invoice_number' => 'BILL-'.$code, 'direction' => 'inbound', 'party_type' => 'supplier',
                    'party_id' => $owner->id, 'party_name_snapshot' => $code, 'invoice_type' => InvoiceType::Rental,
                    'invoice_date' => '2026-10-31', 'grand_total' => '1.25', 'currency_id' => $input['currency_id'],
                    'status' => $i === 51 ? InvoiceStatus::Reversed : InvoiceStatus::Posted,
                ]);
                $bill->sources()->forceCreate($scope + [
                    'source_type' => 'rental_legacy', 'source_document_number' => 'OLD-'.$code, 'source_id' => $i,
                ]);
            }

            return $owners[0];
        });
        $url = self::PERIOD.'&report_type=balance_review';
        $this->getJson(self::ENDPOINT.$url.'&page=2')->assertOk()
            ->assertJsonPath('pagination.total', 51)->assertJsonCount(1, 'tables.1.rows')
            ->assertJsonPath('tables.0.rows.0.0', '51')->assertJsonPath('tables.0.rows.0.1', '1')
            ->assertJsonPath('tables.0.rows.0.3', '62.50')
            ->assertJsonPath('tables.1.rows.0.9', 'Needs reconciliation');
        $this->getJson(self::ENDPOINT.$url.'&balance_status=Needs%20reconciliation')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('tables.0.rows.0.3', '0.00');
        $this->getJson(self::ENDPOINT.$url.'&group_by=owner&page=2')->assertOk()
            ->assertJsonPath('pagination.total', 51)->assertJsonPath('tables.0.rows.0.3', '62.50')
            ->assertJsonPath('tables.1.rows.0.10', 'Needs reconciliation');
        $this->get(self::ENDPOINT.'/export/print'.$url.'&page=2')->assertOk()
            ->assertSee(['REVIEW-01', 'REVIEW-51', '62.50']);
        $this->get(self::ENDPOINT.'/export/print'.self::PERIOD.'&report_type=owner_copy&supplier_id='.$firstOwner)
            ->assertOk()->assertSee(['BILL-REVIEW-01', 'Vehicle unresolved'])->assertDontSee(['REVIEW-02', 'REVIEW-51']);
    }

    public function test_owner_copy_requires_one_owner_and_owner_access_for_screen_and_export(): void
    {
        [, , $input] = $this->loginFixture([RentalAuthorization::REPORT_VIEW]);
        foreach (['', '/export/print', '/export/pdf'] as $path) {
            $url = self::ENDPOINT.$path.self::PERIOD.'&report_type=owner_copy';
            $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('supplier_id');
            $this->getJson($url.'&supplier_id='.$input['party_id'])->assertForbidden();
            $this->getJson($url.'&group_by=owner')->assertUnprocessable()->assertJsonValidationErrors('supplier_id');
            $this->getJson($url.'&group_by=owner&supplier_id='.$input['party_id'])->assertForbidden();
        }
        $this->getJson(self::ENDPOINT.self::PERIOD.'&report_type=balance_review')->assertOk();
        $this->getJson(self::ENDPOINT.self::PERIOD.'&report_type=balance_review&group_by=unknown')
            ->assertUnprocessable()->assertJsonValidationErrors('group_by');
        $this->getJson(self::ENDPOINT.self::PERIOD.'&report_type=summary&group_by=owner')
            ->assertUnprocessable()->assertJsonValidationErrors('group_by');
        $this->getJson(self::ENDPOINT.self::PERIOD.'&report_type=balance_review&balance_status=other&page=0')
            ->assertUnprocessable()->assertJsonValidationErrors(['balance_status', 'page']);
    }
}
