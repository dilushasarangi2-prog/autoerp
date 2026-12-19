<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_terminal_benefits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'payroll_term_benefit_tenant_fk')->restrictOnDelete();
            $table->foreignId('organization_unit_id');
            $table->foreignId('employee_id');
            $table->foreignId('prepared_by');
            $table->string('employee_number', 255);
            $table->string('employee_name', 255);
            $table->string('assessment_reference', 120);
            $table->string('non_cash_reference', 120)->nullable();
            $table->date('termination_date');
            $table->date('retention_date');
            $table->date('direction_deadline')->nullable();
            $table->json('inputs');
            $table->json('assessment');
            $table->string('status', 24);
            $table->unsignedInteger('row_version')->default(1);
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'payroll_term_benefit_id_tenant_uk');
            $table->index(['tenant_id', 'organization_unit_id', 'retention_date'], 'payroll_term_benefit_workspace_date_ix');
            $table->index(['employee_id', 'tenant_id', 'termination_date'], 'payroll_term_benefit_employee_date_ix');
            $table->foreign(['organization_unit_id', 'tenant_id'], 'payroll_term_benefit_workspace_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
            $table->foreign(['employee_id', 'tenant_id'], 'payroll_term_benefit_employee_fk')
                ->references(['id', 'tenant_id'])->on('hr_employees')->restrictOnDelete();
            $table->foreign(['prepared_by', 'tenant_id'], 'payroll_term_benefit_preparer_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_terminal_benefits');
    }
};
