<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_payslip_monthly_withholdings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_ps_monthly_tax_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_id');
            $table->foreignId('tax_table_id');
            $table->foreignId('payer_workspace_id')->nullable();
            $table->foreignId('previous_payslip_id')->nullable();
            $table->date('month_start');
            $table->unsignedInteger('sequence');
            $table->string('taxable_pay_basis', 32);
            $table->decimal('cumulative_taxable', 20, 6);
            $table->decimal('cumulative_withholding', 20, 6);

            $table->unique(['id', 'tenant_id'], 'payroll_ps_monthly_tax_identity_uk');
            $table->unique(['payslip_id', 'tenant_id'], 'payroll_ps_monthly_tax_payslip_uk');
            $table->index(['previous_payslip_id', 'tenant_id'], 'payroll_ps_monthly_tax_previous_ix');
            $table->foreign(['payslip_id', 'tenant_id'], 'payroll_ps_monthly_tax_payslip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
            $table->foreign(['tax_table_id', 'tenant_id'], 'payroll_ps_monthly_tax_table_fk')
                ->references(['id', 'tenant_id'])->on('payroll_tax_tables')->restrictOnDelete();
            $table->foreign(['payer_workspace_id', 'tenant_id'], 'payroll_ps_monthly_tax_payer_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
            $table->foreign(['previous_payslip_id', 'tenant_id'], 'payroll_ps_monthly_tax_previous_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_monthly_withholdings');
    }
};
