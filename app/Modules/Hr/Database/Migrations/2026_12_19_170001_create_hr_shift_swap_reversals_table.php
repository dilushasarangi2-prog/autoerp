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
        Schema::create('hr_shift_swap_reversals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'hr_swap_reversals_tenant_fk')->restrictOnDelete();
            $table->foreignId('shift_swap_id');
            $table->foreignId('reversed_by');
            $table->boolean('requester_restored');
            $table->boolean('target_restored');
            $table->text('reason');
            $table->timestamp('reversed_at');
            $table->unique(['id', 'tenant_id'], 'hr_swap_reversals_id_tenant_uk');
            $table->unique(['shift_swap_id', 'tenant_id'], 'hr_swap_reversals_swap_uk');
            $table->foreign(['shift_swap_id', 'tenant_id'], 'hr_swap_reversals_swap_fk')
                ->references(['id', 'tenant_id'])->on('hr_shift_swaps')->restrictOnDelete();
            $table->foreign(['reversed_by', 'tenant_id'], 'hr_swap_reversals_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_shift_swap_reversals');
    }
};
