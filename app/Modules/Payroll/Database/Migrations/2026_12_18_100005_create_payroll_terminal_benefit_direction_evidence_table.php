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
        Schema::create('payroll_terminal_benefit_direction_evidence', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'payroll_term_direction_tenant_fk')->restrictOnDelete();
            $table->foreignId('event_id');
            $table->foreignId('actor_id');
            $table->date('issued_date');
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'payroll_term_direction_id_tenant_uk');
            $table->unique('event_id', 'payroll_term_direction_event_uk');
            $table->foreign(['event_id', 'tenant_id'], 'payroll_term_direction_event_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefit_events')->restrictOnDelete();
            $table->foreign(['actor_id', 'tenant_id'], 'payroll_term_direction_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_terminal_benefit_direction_evidence');
    }
};
