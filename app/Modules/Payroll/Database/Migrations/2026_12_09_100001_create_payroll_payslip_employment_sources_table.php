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
        Schema::create('payroll_payslip_employment_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_ps_emp_src_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_id');
            $table->date('effective_start');
            $table->date('effective_end');

            $table->unique(['id', 'tenant_id'], 'payroll_ps_emp_src_id_tenant_uk');
            $table->unique(['payslip_id', 'tenant_id'], 'payroll_ps_emp_src_payslip_uk');
            $table->foreign(['payslip_id', 'tenant_id'], 'payroll_ps_emp_src_payslip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_employment_sources');
    }
};
