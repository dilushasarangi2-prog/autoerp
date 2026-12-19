<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_payslip_lump_sum_withholdings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_ps_lump_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_id');
            $table->foreignId('tax_table_id');
            $table->foreignId('payer_workspace_id')->nullable();
            $table->string('tax_table_code', 32);
            $table->date('year_start');
            $table->decimal('paid_regular_pay', 20, 6);
            $table->decimal('paid_regular_tax', 20, 6);
            $table->decimal('paid_lump_sum_pay', 20, 6);
            $table->decimal('paid_lump_sum_tax', 20, 6);
            $table->decimal('projected_regular_pay', 20, 6);
            $table->decimal('projected_regular_tax', 20, 6);
            $table->decimal('projected_lump_sum_pay', 20, 6);
            $table->decimal('estimated_annual_pay', 20, 6);
            $table->decimal('estimated_annual_tax', 20, 6);
            $table->unique(['id', 'tenant_id'], 'payroll_ps_lump_identity_uk');
            $table->unique(['payslip_id', 'tenant_id'], 'payroll_ps_lump_slip_uk');
            $table->index(['tenant_id', 'year_start'], 'payroll_ps_lump_year_ix');
            $table->foreign(['payslip_id', 'tenant_id'], 'payroll_ps_lump_slip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
            $table->foreign(['tax_table_id', 'tenant_id'], 'payroll_ps_lump_table_fk')
                ->references(['id', 'tenant_id'])->on('payroll_tax_tables')->restrictOnDelete();
            $table->foreign(['payer_workspace_id', 'tenant_id'], 'payroll_ps_lump_payer_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_lump_sum_withholdings');
    }
};
