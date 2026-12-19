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
        Schema::create('payroll_payslip_salary_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_ps_salary_src_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_id');
            $table->foreignId('salary_assignment_id');
            $table->decimal('hourly_rate', 20, 6);

            $table->unique(['id', 'tenant_id'], 'payroll_ps_salary_src_id_tenant_uk');
            $table->unique(['payslip_id', 'tenant_id'], 'payroll_ps_salary_src_payslip_uk');
            $table->index(['salary_assignment_id', 'tenant_id'], 'payroll_ps_salary_src_assignment_ix');
            $table->foreign(['payslip_id', 'tenant_id'], 'payroll_ps_salary_src_payslip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
            $table->foreign(['salary_assignment_id', 'tenant_id'], 'payroll_ps_salary_src_assignment_fk')
                ->references(['id', 'tenant_id'])->on('payroll_employee_salary_assignments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_salary_sources');
    }
};
