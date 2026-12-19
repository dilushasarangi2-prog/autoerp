<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_withholding_openings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_wh_opening_tenant_fk')->restrictOnDelete();
            $table->foreignId('assignment_id');
            $table->date('covered_through');
            $table->decimal('taxable_pay', 20, 6);
            $table->decimal('withheld', 20, 6);
            $table->string('reference', 120);
            $table->unique(['id', 'tenant_id'], 'payroll_wh_opening_identity_uk');
            $table->unique(['assignment_id', 'tenant_id'], 'payroll_wh_opening_assignment_uk');
            $table->foreign(['assignment_id', 'tenant_id'], 'payroll_wh_opening_assignment_fk')
                ->references(['id', 'tenant_id'])->on('payroll_employee_withholding_assignments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_withholding_openings');
    }
};
