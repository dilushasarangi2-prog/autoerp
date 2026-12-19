<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_payslip_withholding_formulas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_ps_wh_formula_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_id');
            $table->decimal('threshold_from', 20, 6);
            $table->decimal('threshold_to', 20, 6)->nullable();
            $table->decimal('rate_percentage', 5, 2);
            $table->decimal('fixed_deduction', 20, 6);
            $table->unique(['id', 'tenant_id'], 'payroll_ps_wh_formula_identity_uk');
            $table->unique(['payslip_id', 'tenant_id'], 'payroll_ps_wh_formula_slip_uk');
            $table->foreign(['payslip_id', 'tenant_id'], 'payroll_ps_wh_formula_slip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_withholding_formulas');
    }
};
