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
        Schema::create('payroll_pay_period_workspace_closures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_period_closure_tenant_fk')->restrictOnDelete();
            $table->foreignId('pay_period_id');
            $table->foreignId('organization_unit_id');

            $table->unique(['id', 'tenant_id'], 'payroll_period_closure_id_tenant_uk');
            $table->unique(['pay_period_id', 'tenant_id', 'organization_unit_id'], 'payroll_period_closure_period_org_uk');
            $table->index(['organization_unit_id', 'tenant_id'], 'payroll_period_closure_org_ix');
            $table->foreign(['pay_period_id', 'tenant_id'], 'payroll_period_closure_period_fk')
                ->references(['id', 'tenant_id'])->on('payroll_pay_periods')->restrictOnDelete();
            $table->foreign(['organization_unit_id', 'tenant_id'], 'payroll_period_closure_org_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_pay_period_workspace_closures');
    }
};
