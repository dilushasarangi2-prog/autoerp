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
        }
        $this->getJson(self::ENDPOINT.self::PERIOD.'&report_type=balance_review')->assertOk();
        $this->getJson(self::ENDPOINT.self::PERIOD.'&report_type=balance_review&balance_status=other&page=0')
            ->assertUnprocessable()->assertJsonValidationErrors(['balance_status', 'page']);
    }
}
