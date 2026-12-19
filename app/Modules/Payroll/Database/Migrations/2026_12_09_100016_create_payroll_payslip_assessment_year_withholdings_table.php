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
        Schema::create('payroll_payslip_assessment_year_withholdings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_ps_annual_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_id');
            $table->foreignId('payer_workspace_id')->nullable();
            $table->date('year_start');
            $table->date('opening_through')->nullable();
            $table->decimal('opening_taxable_pay', 20, 6);
            $table->decimal('opening_withheld', 20, 6);
            $table->string('opening_reference', 120)->nullable();
            $table->decimal('cumulative_taxable_pay', 20, 6);
            $table->decimal('withheld_before', 20, 6);
            $table->decimal('tax_due', 20, 6);
            $table->unique(['id', 'tenant_id'], 'payroll_ps_annual_identity_uk');
            $table->unique(['payslip_id', 'tenant_id'], 'payroll_ps_annual_slip_uk');
            $table->index(['tenant_id', 'year_start'], 'payroll_ps_annual_year_ix');
            $table->foreign(['payslip_id', 'tenant_id'], 'payroll_ps_annual_slip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
            $table->foreign(['payer_workspace_id', 'tenant_id'], 'payroll_ps_annual_payer_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_assessment_year_withholdings');
    }
};
