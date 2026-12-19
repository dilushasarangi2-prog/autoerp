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
        Schema::create('payroll_payslip_arrears_credits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'payroll_ps_arrears_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_id');
            $table->string('worksheet_reference', 200);
            $table->json('prior_periods');
            $table->decimal('arrears_amount', 20, 6);
            $table->decimal('current_year_tax', 20, 6);
            $table->decimal('prior_year_tax', 20, 6);
            $table->decimal('withholding_before_credit', 20, 6);
            $table->decimal('credit', 20, 6);
            $table->unique(['id', 'tenant_id'], 'payroll_ps_arrears_identity_uk');
            $table->unique(['payslip_id', 'tenant_id'], 'payroll_ps_arrears_slip_uk');
            $table->foreign(['payslip_id', 'tenant_id'], 'payroll_ps_arrears_slip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payslip_arrears_credits');
    }
};
