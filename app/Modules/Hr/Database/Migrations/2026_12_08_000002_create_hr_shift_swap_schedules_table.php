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
        Schema::create('hr_shift_swap_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'hr_swap_schedule_tenant_fk')->restrictOnDelete();
            $table->foreignId('shift_swap_id');
            $table->time('requester_start_time');
            $table->time('requester_end_time');
            $table->boolean('requester_ends_next_day');
            $table->time('target_start_time');
            $table->time('target_end_time');
            $table->boolean('target_ends_next_day');
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'hr_swap_schedule_id_tenant_uk');
            $table->unique(['shift_swap_id', 'tenant_id'], 'hr_swap_schedule_swap_uk');
            $table->foreign(['shift_swap_id', 'tenant_id'], 'hr_swap_schedule_swap_fk')
                ->references(['id', 'tenant_id'])->on('hr_shift_swaps')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_shift_swap_schedules');
    }
};
