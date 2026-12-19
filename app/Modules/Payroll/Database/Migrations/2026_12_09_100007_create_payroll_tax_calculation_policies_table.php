<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_tax_calculation_policies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_tax_calc_policy_tenant_fk')->restrictOnDelete();
            $table->foreignId('tax_table_id');
            $table->string('withholding_basis', 24);
            $table->string('taxable_pay_basis', 32);
            $table->unique(['id', 'tenant_id'], 'payroll_tax_calc_policy_identity_uk');
            $table->unique(['tax_table_id', 'tenant_id'], 'payroll_tax_calc_policy_table_uk');
            $table->foreign(['tax_table_id', 'tenant_id'], 'payroll_tax_calc_policy_table_fk')
                ->references(['id', 'tenant_id'])->on('payroll_tax_tables')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_tax_calculation_policies');
    }
};
