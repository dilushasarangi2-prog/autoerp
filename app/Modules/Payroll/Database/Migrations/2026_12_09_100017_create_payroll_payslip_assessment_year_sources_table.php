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
        Schema::create('payroll_payslip_assessment_year_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_ps_annual_src_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_id');
            $table->foreignId('source_payslip_id');
            $table->decimal('taxable_pay', 20, 6);
            $table->decimal('withheld', 20, 6);
            $table->unique(['id', 'tenant_id'], 'payroll_ps_annual_src_identity_uk');
            $table->unique(['payslip_id', 'tenant_id', 'source_payslip_id'], 'payroll_ps_annual_src_slip_uk');
            $table->index(['source_payslip_id', 'tenant_id'], 'payroll_ps_annual_src_reverse_ix');
            $table->foreign(['payslip_id', 'tenant_id'], 'payroll_ps_annual_src_slip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
            $table->foreign(['source_payslip_id', 'tenant_id'], 'payroll_ps_annual_src_history_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_assessment_year_sources');
    }
};
