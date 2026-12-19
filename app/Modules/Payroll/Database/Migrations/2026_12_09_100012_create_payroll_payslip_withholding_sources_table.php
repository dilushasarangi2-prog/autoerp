<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_payslip_withholding_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_ps_wh_source_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_id');
            $table->foreignId('tax_table_id')->nullable();
            $table->foreignId('withholding_assignment_id')->nullable();
            $table->string('tax_table_code', 32)->nullable();
            $table->string('assessment_reference', 120)->nullable();
            $table->string('taxable_pay_basis', 32);
            $table->decimal('taxable_pay', 20, 6);
            $table->unique(['id', 'tenant_id'], 'payroll_ps_wh_source_identity_uk');
            $table->unique(['payslip_id', 'tenant_id'], 'payroll_ps_wh_source_slip_uk');
            $table->foreign(['payslip_id', 'tenant_id'], 'payroll_ps_wh_source_slip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
            $table->foreign(['tax_table_id', 'tenant_id'], 'payroll_ps_wh_source_table_fk')
                ->references(['id', 'tenant_id'])->on('payroll_tax_tables')->restrictOnDelete();
            $table->foreign(['withholding_assignment_id', 'tenant_id'], 'payroll_ps_wh_source_assignment_fk')
                ->references(['id', 'tenant_id'])->on('payroll_employee_withholding_assignments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_withholding_sources');
    }
};
