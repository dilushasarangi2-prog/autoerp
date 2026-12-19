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
        Schema::create('payroll_terminal_benefit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'payroll_term_event_tenant_fk')->restrictOnDelete();
            $table->foreignId('terminal_benefit_id');
            $table->foreignId('actor_id');
            $table->foreignId('finance_journal_id')->nullable();
            $table->string('action', 32);
            $table->unsignedInteger('benefit_version');
            $table->date('business_date');
            $table->date('direction_received_date')->nullable();
            $table->string('reference', 120)->nullable();
            $table->text('reason')->nullable();
            $table->decimal('release_amount', 20, 6)->nullable();
            $table->decimal('remit_amount', 20, 6)->nullable();
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'payroll_term_event_id_tenant_uk');
            $table->unique(['terminal_benefit_id', 'benefit_version'], 'payroll_term_event_version_uk');
            $table->foreign(['terminal_benefit_id', 'tenant_id'], 'payroll_term_event_benefit_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefits')->restrictOnDelete();
            $table->foreign(['actor_id', 'tenant_id'], 'payroll_term_event_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['finance_journal_id', 'tenant_id'], 'payroll_term_event_journal_fk')
                ->references(['id', 'tenant_id'])->on('finance_journal_entries')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_terminal_benefit_events');
    }
};
