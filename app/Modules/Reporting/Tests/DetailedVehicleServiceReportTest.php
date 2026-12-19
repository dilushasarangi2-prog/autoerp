<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Reporting\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Reporting\Services\DetailedVehicleServiceReportService;
use Tests\TestCase;

final class DetailedVehicleServiceReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_detailed_vehicle_service_report_excludes_cancelled_void_and_reversed_invoices(): void
    {
        $now = now();
        $tenantId = (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => 'TEN-DETVS',
            'name' => 'Detailed VS Tenant',
            'slug' => 'det-vs-'.Str::lower(Str::random(6)),
            'status' => 'active',
            'status_changed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $customerId = (int) DB::table('customers')->insertGetId([
            'tenant_id' => $tenantId,
            'customer_number' => 'CUS-DETVS',
            'code' => 'CUS-DETVS',
            'name' => 'Service Customer',
            'customer_type' => 'individual',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $vehicleId = (int) DB::table('vehicles')->insertGetId([
            'tenant_id' => $tenantId,
            'vehicle_number' => 'VEH-DETVS',
            'registration_number' => 'DET-001',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $jobId = (int) DB::table('vehicle_service_jobs')->insertGetId([
            'tenant_id' => $tenantId,
            'job_number' => 'VSJ-DET-01',
            'job_date' => '2026-11-05',
            'type' => 'body_wash',
            'customer_id' => $customerId,
            'vehicle_id' => $vehicleId,
            'status' => 'invoiced',
            'grand_total' => '500.000000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('vehicle_service_job_lines')->insert([
            'tenant_id' => $tenantId,
            'vehicle_service_job_id' => $jobId,
            'line_number' => 1,
            'line_source_type' => 'service',
            'description' => 'Full Service',
            'quantity' => '1.000000',
            'unit_cost' => '200.000000',
            'unit_price' => '500.000000',
            'discount_amount' => '0.000000',
            'tax_amount' => '0.000000',
            'charge_amount' => '0.000000',
            'line_total' => '500.000000',
            'is_billable' => true,
            'status' => 'completed',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ([
            ['INV-DET-POSTED', 'posted', '500.000000', '200.000000', '300.000000'],
            ['INV-DET-CANCELLED', 'cancelled', '900.000000', '0.000000', '900.000000'],
            ['INV-DET-VOID', 'void', '800.000000', '0.000000', '800.000000'],
            ['INV-DET-REVERSED', 'reversed', '700.000000', '700.000000', '0.000000'],
        ] as [$num, $status, $total, $paid, $remaining]) {
            $invoiceId = (int) DB::table('invoices')->insertGetId([
                'tenant_id' => $tenantId,
                'invoice_number' => $num,
                'invoice_type' => 'service',
                'direction' => 'outbound',
                'party_type' => 'customer',
                'party_id' => $customerId,
                'invoice_date' => '2026-11-05',
                'status' => $status,
                'grand_total' => $total,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('invoice_balances')->insert([
                'tenant_id' => $tenantId,
                'invoice_id' => $invoiceId,
                'invoice_total' => $total,
                'paid_amount' => $paid,
                'credit_allocated_amount' => '0.000000',
                'debit_allocated_amount' => '0.000000',
                'refunded_amount' => '0.000000',
                'remaining_amount' => $remaining,
                'status' => 'unpaid',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('vehicle_service_invoice_links')->insert([
                'tenant_id' => $tenantId,
                'vehicle_service_job_id' => $jobId,
                'invoice_id' => $invoiceId,
                'source_line_total' => $total,
                'allocated_adjustment_total' => '0.000000',
                'invoice_total' => $total,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $report = app(DetailedVehicleServiceReportService::class)->run([
            'tenant_id' => $tenantId,
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
        ]);

        $this->assertCount(1, $report['data']);
        $row = $report['data'][0];
        $this->assertSame('500.000000', $row['invoice_total']);
        $this->assertSame('200.000000', $row['paid_total']);
        $this->assertSame('300.000000', $row['balance_due']);
        $this->assertSame('invoiced', $row['invoice_progress']);
        $this->assertSame('partially_paid', $row['payment_progress']);
    }
}
