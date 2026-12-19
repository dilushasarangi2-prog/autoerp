<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_employee_withholding_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('row_version')->default(1);
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_wh_assignment_tenant_fk')->restrictOnDelete();
            $table->foreignId('organization_unit_id');
            $table->foreignId('employee_id');
            $table->foreignId('tax_table_id');
            $table->date('effective_from');
            $table->date('effective_through')->nullable();
            $table->string('assessment_reference', 120);
            $table->timestamps();
            $table->unique(['id', 'tenant_id'], 'payroll_wh_assignment_identity_uk');
            $table->unique(['tenant_id', 'employee_id', 'organization_unit_id', 'effective_from'], 'payroll_wh_assignment_employee_start_uk');
            $table->index(['tenant_id', 'organization_unit_id', 'effective_from'], 'payroll_wh_assignment_workspace_start_ix');
            $table->foreign(['organization_unit_id', 'tenant_id'], 'payroll_wh_assignment_workspace_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
            $table->foreign(['employee_id', 'tenant_id'], 'payroll_wh_assignment_employee_fk')
                ->references(['id', 'tenant_id'])->on('hr_employees')->restrictOnDelete();
            $table->foreign(['tax_table_id', 'tenant_id'], 'payroll_wh_assignment_table_fk')
                ->references(['id', 'tenant_id'])->on('payroll_tax_tables')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_employee_withholding_assignments');
    }
};
