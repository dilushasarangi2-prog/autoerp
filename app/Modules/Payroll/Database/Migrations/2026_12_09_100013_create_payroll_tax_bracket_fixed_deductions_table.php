<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_tax_bracket_fixed_deductions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_tax_fixed_deduction_tenant_fk')->restrictOnDelete();
            $table->foreignId('tax_bracket_id');
            $table->decimal('amount', 20, 6);
            $table->unique(['id', 'tenant_id'], 'payroll_tax_fixed_deduction_identity_uk');
            $table->unique(['tax_bracket_id', 'tenant_id'], 'payroll_tax_fixed_deduction_bracket_uk');
            $table->foreign(['tax_bracket_id', 'tenant_id'], 'payroll_tax_fixed_deduction_bracket_fk')
                ->references(['id', 'tenant_id'])->on('payroll_tax_brackets')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_tax_bracket_fixed_deductions');
    }
};
