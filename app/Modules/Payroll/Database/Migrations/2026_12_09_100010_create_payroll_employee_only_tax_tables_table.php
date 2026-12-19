<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_employee_only_tax_tables', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_tax_employee_only_tenant_fk')->restrictOnDelete();
            $table->foreignId('tax_table_id');
            $table->unique(['id', 'tenant_id'], 'payroll_tax_employee_only_identity_uk');
            $table->unique(['tax_table_id', 'tenant_id'], 'payroll_tax_employee_only_table_uk');
            $table->foreign(['tax_table_id', 'tenant_id'], 'payroll_tax_employee_only_table_fk')
                ->references(['id', 'tenant_id'])->on('payroll_tax_tables')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_employee_only_tax_tables');
    }
};
