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
        Schema::create('payroll_pay_period_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_period_event_tenant_fk')->restrictOnDelete();
            $table->foreignId('pay_period_id');
            $table->foreignId('organization_unit_id')->nullable();
            $table->foreignId('actor_id');
            $table->unsignedBigInteger('period_version');
            $table->boolean('is_closed');
            $table->string('reason', 500);
            $table->timestamp('occurred_at');

            $table->unique(['id', 'tenant_id'], 'payroll_period_event_id_tenant_uk');
            $table->unique(['pay_period_id', 'tenant_id', 'period_version'], 'payroll_period_event_version_uk');
            $table->index(['organization_unit_id', 'tenant_id'], 'payroll_period_event_org_ix');
            $table->index(['actor_id', 'tenant_id'], 'payroll_period_event_actor_ix');
            $table->foreign(['pay_period_id', 'tenant_id'], 'payroll_period_event_period_fk')
                ->references(['id', 'tenant_id'])->on('payroll_pay_periods')->restrictOnDelete();
            $table->foreign(['organization_unit_id', 'tenant_id'], 'payroll_period_event_org_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
            $table->foreign(['actor_id', 'tenant_id'], 'payroll_period_event_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_pay_period_events');
    }
};
