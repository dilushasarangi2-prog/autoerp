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
        Schema::create('payroll_retroactive_pay_day_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'payroll_retro_days_tenant_fk')->restrictOnDelete();
            $table->foreignId('retroactive_pay_source_id');
            $table->json('amounts_by_date');

            $table->unique(['id', 'tenant_id'], 'payroll_retro_days_id_tenant_uk');
            $table->unique(['retroactive_pay_source_id', 'tenant_id'], 'payroll_retro_days_source_uk');
            $table->foreign(['retroactive_pay_source_id', 'tenant_id'], 'payroll_retro_days_source_fk')
                ->references(['id', 'tenant_id'])->on('payroll_retroactive_pay_sources')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_retroactive_pay_day_allocations');
    }
};
