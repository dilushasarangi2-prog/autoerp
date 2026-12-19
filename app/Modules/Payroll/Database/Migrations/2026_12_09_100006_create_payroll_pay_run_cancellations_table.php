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
        Schema::create('payroll_pay_run_cancellations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_run_cancel_tenant_fk')->restrictOnDelete();
            $table->foreignId('pay_run_id');
            $table->foreignId('actor_id');
            $table->string('reason', 500);
            $table->timestamp('cancelled_at');

            $table->unique(['id', 'tenant_id'], 'payroll_run_cancel_id_tenant_uk');
            $table->unique(['pay_run_id', 'tenant_id'], 'payroll_run_cancel_run_uk');
            $table->index(['actor_id', 'tenant_id'], 'payroll_run_cancel_actor_ix');
            $table->foreign(['pay_run_id', 'tenant_id'], 'payroll_run_cancel_run_fk')
                ->references(['id', 'tenant_id'])->on('payroll_pay_runs')->restrictOnDelete();
            $table->foreign(['actor_id', 'tenant_id'], 'payroll_run_cancel_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_pay_run_cancellations');
    }
};
