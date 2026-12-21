<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Customer\Models\Customer;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Payment\Models\Payment;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Tests\Support\CurrencyFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\TestCase;

final class CustomerAccountReportTest extends TestCase
{
    use BuildsRentalFixture, RefreshDatabase;

    private const ENDPOINT = '/api/v1/vehicle-rental/reports/customer-accounts';

    private const PERIOD = '?start_date=2026-10-01&end_date=2026-10-31';

    public function test_review_and_customer_copy_show_only_posted_rental_movements_in_scope(): void
    {
        [$context, $input] = $this->loginFixture();
        $agreement = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $input) {
            $agreement = app(AgreementService::class)->create(AgreementKind::Customer, $context, $input);
            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $attributes = $scope + [
                'direction' => 'outbound', 'party_type' => 'customer', 'party_id' => $input['party_id'],
                'party_code_snapshot' => 'C-007', 'party_name_snapshot' => 'Sample Customer',
                'invoice_type' => InvoiceType::Rental, 'currency_id' => $input['currency_id'],
                'invoice_date' => '2026-10-01', 'status' => InvoiceStatus::Posted,
                'grand_total' => '1000', 'currency_code_snapshot' => 'LKR',
            ];
            $create = function (string $number, array $overrides = []) use ($agreement, $attributes): Invoice {
                $invoice = Invoice::query()->forceCreate(['invoice_number' => $number] + $overrides + $attributes);
                $invoice->sources()->forceCreate([
                    'tenant_id' => $invoice->tenant_id, 'organization_unit_id' => $invoice->organization_unit_id,
                    'source_type' => 'rental_legacy', 'source_id' => $invoice->id, 'source_document_number' => $agreement->reference,
                ]);

                return $invoice;
            };
            $prior = $create('PRIOR', ['invoice_date' => '2026-09-30']);
            $invoice = $create('RENT-OCT', ['due_date' => '2026-10-14', 'grand_total' => '240']);
            $invoice->lines()->forceCreate($scope + [
                'line_number' => 1, 'description' => 'Extra hours', 'quantity' => '2.5',
                'unit_price' => '100', 'line_total' => '250', 'metadata' => ['rental_unit' => 'hrs'],
            ]);
            $invoice->adjustments()->forceCreate($scope + [
                'name' => 'Discount', 'adjustment_type' => 'discount', 'effect' => 'decrease',
                'amount' => '10', 'description' => 'Private review note',
            ]);
            $create('CREDIT', ['invoice_date' => '2026-10-07', 'invoice_type' => InvoiceType::Credit, 'grand_total' => '40']);
            $payment = Payment::query()->forceCreate($scope + [
                'payment_number' => 'RCPT-OCT', 'payment_type' => 'customer_receipt',
                'direction' => 'inbound', 'party_type' => 'customer', 'party_id' => $input['party_id'],
                'payment_date' => '2026-09-30', 'cheque_number' => 'PRIVATE-CHEQUE',
                'total_amount' => '800', 'posting_status' => 'posted',
            ]);
            $payment->allocations()->forceCreate($scope + [
                'invoice_id' => $prior->id, 'invoice_number_snapshot' => $prior->invoice_number,
                'invoice_exchange_rate_snapshot' => '1', 'invoice_total' => '1000',
                'invoice_balance_before' => '1000', 'allocated_amount' => '700', 'invoice_balance_after' => '300',
                'allocation_date' => '2026-10-31', 'status' => 'reversed',
                'metadata' => ['reversal' => ['reversal_date' => '2026-11-03']],
            ]);
            $create('OTHER-CURRENCY', [
                'invoice_type' => InvoiceType::Credit, 'currency_id' => CurrencyFixture::create(['decimal_places' => 3]),
                'currency_code_snapshot' => 'OMR', 'grand_total' => '10.123',
            ]);
            $create('MISSING-REVERSAL-DATE', ['invoice_date' => '2026-12-01', 'status' => InvoiceStatus::Reversed]);
            $create('DRAFT-INV', ['status' => InvoiceStatus::Draft]);
            $create('FUTURE-INV', ['invoice_date' => '2026-11-01']);
            $other = Customer::query()->forceCreate([
                'tenant_id' => $context->tenantId, 'customer_number' => 'C-008', 'code' => 'C-008',
                'name' => 'Other customer', 'customer_type' => 'individual', 'status' => 'active',
            ]);
            $create('OTHER-CUSTOMER', ['party_id' => $other->id, 'party_name_snapshot' => $other->name]);
            $branch = OrganizationUnitFixture::create(['tenant_id' => $context->tenantId, 'code' => 'OTHER', 'name' => 'Another branch']);
            $create('HIDDEN-INV', ['organization_unit_id' => $branch]);
            Invoice::query()->forceCreate(['invoice_number' => 'NON-RENTAL'] + $attributes);

            return $agreement;
        });

        $customer = self::PERIOD.'&customer_id='.$input['party_id'];
        $review = $customer.'&report_type=balance_review';
        $this->getJson(self::ENDPOINT.$review)->assertOk()->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('tables.0.rows.0.3', '500.00')->assertJsonPath('tables.0.rows.1.4', '-10.123');
        $this->getJson(self::ENDPOINT.$review.'&balance_status=Receivable')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('tables.1.rows.0.1', $agreement->reference)
            ->assertJsonPath('tables.1.rows.0.8', '500.00');
        $this->get(self::ENDPOINT.'/export/html'.$review.'&balance_status=Net%20credit')
            ->assertOk()->assertSee(['OMR', '-10.123'])->assertDontSee('LKR');

        $copy = $customer.'&report_type=customer_copy';
        $private = ['PRIVATE-CHEQUE', 'Private review note', 'OTHER-CUSTOMER', 'HIDDEN-INV', 'DRAFT-INV', 'FUTURE-INV', 'NON-RENTAL'];
        $this->getJson(self::ENDPOINT.$copy)->assertOk()->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('tables.0.rows.0.6', '1,000.00')->assertJsonPath('tables.0.rows.1.6', '240.00')
            ->assertJsonPath('tables.0.rows.2.3', '2.5 hrs')->assertJsonPath('tables.0.rows.3.5', '-10.00')
            ->assertJsonPath('tables.0.rows.4.6', '-40.00')->assertJsonPath('tables.0.rows.5.6', '-700.00')
            ->assertJsonPath('tables.0.rows.6.6', '500.00')->assertSee(['Due 2026-10-14', 'Receipt applied', 'Amount outstanding'])
            ->assertDontSee($private);
        $this->getJson(self::ENDPOINT.$copy.'&page=2')->assertOk()->assertJsonPath('tables.0.rows.2.6', '-10.123');
        $this->getJson(self::ENDPOINT.$copy.'&agreement_id=999999')->assertOk()->assertJsonCount(0, 'tables.0.rows');
        $this->get(self::ENDPOINT.'/export/print'.$copy.'&page=2')->assertOk()
            ->assertSee(['Sample Customer', $agreement->reference, 'RENT-OCT', 'RCPT-OCT', 'LKR', 'OMR', '-10.123'])
            ->assertDontSee($private);
        $pdf = $this->get(self::ENDPOINT.'/export/pdf'.$copy)->assertOk();
        self::assertStringStartsWith('%PDF', $pdf->getContent());
        self::assertSame(2, preg_match_all('~/Type\s*/Page\b~', $pdf->getContent()));

        $combined = $copy.'&group_by=customer';
        $this->getJson(self::ENDPOINT.$combined)->assertOk()->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('tables.0.title', 'C-007 - Sample Customer / LKR')
            ->assertJsonPath('tables.0.columns.2', 'Agreement')
            ->assertJsonPath('tables.0.rows.0.5', '1,000.00')->assertJsonPath('tables.0.rows.1.2', $agreement->reference)
            ->assertJsonPath('tables.0.rows.2.5', '240.00')->assertJsonPath('tables.0.rows.4.5', '-40.00')
            ->assertJsonPath('tables.0.rows.6.5', '-700.00')->assertJsonPath('tables.0.rows.7.5', '500.00')
            ->assertSee(['Due 2026-10-14', 'Amount outstanding'])->assertDontSee($private);
        $this->get(self::ENDPOINT.'/export/html'.$combined.'&page=2')->assertOk()
            ->assertSee(['LKR', 'OMR', '-10.123', '500.00', 'RCPT-OCT'])->assertDontSee($private);
        $combinedPdf = $this->get(self::ENDPOINT.'/export/pdf'.$combined)->assertOk();
        self::assertSame(2, preg_match_all('~/Type\s*/Page\b~', $combinedPdf->getContent()));

        $this->getJson(self::ENDPOINT.'?start_date=2026-11-01&end_date=2026-11-30&report_type=customer_copy&customer_id='.$input['party_id'])
            ->assertOk()->assertJsonPath('tables.0.rows.0.6', '500.00')
            ->assertSee('Receipt allocation reversed')->assertJsonPath('tables.0.rows.2.6', '700.00')
            ->assertJsonPath('tables.0.rows.3.6', '2,200.00');
        $december = '?start_date=2026-12-01&end_date=2026-12-31&customer_id='.$input['party_id'];
        $this->getJson(self::ENDPOINT.$december.'&report_type=balance_review&balance_status=Needs%20reconciliation')
            ->assertOk()->assertJsonPath('tables.0.rows.0.1', '1')->assertJsonPath('tables.0.rows.0.3', '0.00');
        $this->getJson(self::ENDPOINT.$december.'&report_type=customer_copy')
            ->assertOk()->assertSee(['Pending', 'Needs reconciliation']);
        $november = '?start_date=2026-11-01&end_date=2026-11-30&group_by=customer&customer_id='.$input['party_id'];
        $this->getJson(self::ENDPOINT.$november.'&report_type=customer_copy')->assertOk()
            ->assertSee(['Receipt allocation reversed', '2,200.00'])->assertJsonPath('tables.0.rows.3.4', '700.00');
        $carried = $november.'&report_type=balance_review&carried_only=1';
        $this->getJson(self::ENDPOINT.$carried)->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('tables.0.rows.0.4', '-10.123')->assertJsonPath('tables.1.rows.0.1', 'OMR');
        $this->get(self::ENDPOINT.'/export/print'.$carried)->assertOk()
            ->assertSee(['no period activity', 'OMR', '-10.123'])->assertDontSee('LKR');
        $this->getJson(self::ENDPOINT.$carried.'&balance_status=Receivable')->assertOk()->assertJsonPath('pagination.total', 0);
    }

    public function test_combined_status_and_carried_filter_use_the_entire_selected_customer_account(): void
    {
        [$context, $input] = $this->loginFixture();
        $first = $this->withTenantExecutionContext($context->tenantId, function () use ($context, $input) {
            $scope = ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId];
            $service = app(AgreementService::class);
            $first = $service->create(AgreementKind::Customer, $context, $input);
            $second = $service->create(AgreementKind::Customer, $context, ['reference' => 'SECOND'] + $input);
            foreach ([
                [$first, 'UNPAID', InvoiceType::Rental, '2026-09-30', '100'],
                [$second, 'CREDIT', InvoiceType::Credit, '2026-10-01', '130'],
            ] as [$agreement, $number, $type, $date, $amount]) {
                $invoice = Invoice::query()->forceCreate($scope + [
                    'invoice_number' => $number, 'invoice_type' => $type, 'invoice_date' => $date,
                    'direction' => 'outbound', 'party_type' => 'customer', 'party_id' => $input['party_id'],
                    'currency_id' => $input['currency_id'], 'status' => InvoiceStatus::Posted, 'grand_total' => $amount,
                ]);
                $invoice->sources()->forceCreate($scope + [
                    'source_type' => 'rental_legacy', 'source_id' => $invoice->id, 'source_document_number' => $agreement->reference,
                ]);
            }

            return $first;
        });
        $review = self::ENDPOINT.self::PERIOD.'&report_type=balance_review';
        $this->getJson($review.'&group_by=agreement&carried_only=1')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('tables.0.rows.0.3', '100.00');
        $this->getJson($review.'&group_by=customer&carried_only=1')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson($review.'&group_by=customer&carried_only=0&balance_status=Net%20credit')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('tables.0.rows.0.4', '-30.00');
        $this->getJson($review.'&group_by=customer&agreement_id='.$first->id)->assertOk()
            ->assertJsonPath('tables.1.rows.0.1', $first->reference)->assertJsonPath('tables.0.rows.0.3', '100.00');
    }

    public function test_customer_copy_requires_customer_view_and_one_recipient_on_every_path(): void
    {
        [, $input] = $this->loginFixture([RentalAuthorization::REPORT_VIEW, RentalAuthorization::OWNER_VIEW]);
        foreach (['', '/export/print', '/export/html', '/export/pdf'] as $path) {
            $url = self::ENDPOINT.$path.self::PERIOD.'&report_type=customer_copy';
            $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('customer_id');
            $this->getJson($url.'&customer_id='.$input['party_id'])->assertForbidden();
            $this->getJson($url.'&group_by=customer')->assertUnprocessable()->assertJsonValidationErrors('customer_id');
            $this->getJson($url.'&group_by=customer&customer_id='.$input['party_id'])->assertForbidden();
            $this->getJson($url.'&customer_id='.$input['party_id'].'&carried_only=1')->assertUnprocessable()->assertJsonValidationErrors('carried_only');
        }
        $review = self::ENDPOINT.self::PERIOD.'&report_type=balance_review';
        $this->getJson($review)->assertOk();
        $this->getJson($review.'&group_by=owner&carried_only=2')->assertUnprocessable()->assertJsonValidationErrors(['group_by', 'carried_only']);
        $this->getJson($review.'&balance_status=Payable&page=0')->assertUnprocessable()->assertJsonValidationErrors(['balance_status', 'page']);
        $this->getJson(self::ENDPOINT.self::PERIOD.'&report_type=owner_copy')->assertUnprocessable()->assertJsonValidationErrors('report_type');
    }
}
