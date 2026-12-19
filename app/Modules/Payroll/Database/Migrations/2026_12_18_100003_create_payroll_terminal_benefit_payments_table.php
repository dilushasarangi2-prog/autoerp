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
        Schema::create('payroll_terminal_benefit_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'payroll_term_payment_tenant_fk')->restrictOnDelete();
            $table->foreignId('source_event_id');
            $table->foreignId('actor_id');
            $table->foreignId('funding_account_id');
            $table->foreignId('finance_journal_id')->nullable();
            $table->foreignId('reversal_of_id')->nullable();
            $table->string('payable', 24);
            $table->decimal('amount', 20, 6);
            $table->date('payment_date');
            $table->string('reference', 120);
            $table->text('reversal_reason')->nullable();
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'payroll_term_payment_id_tenant_uk');
            $table->unique(['reversal_of_id', 'tenant_id'], 'payroll_term_payment_single_reversal_uk');
            $table->unique(['finance_journal_id', 'tenant_id'], 'payroll_term_payment_journal_uk');
            $table->index(['source_event_id', 'tenant_id', 'payable', 'payment_date'], 'payroll_term_payment_source_date_ix');
            $table->foreign(['source_event_id', 'tenant_id'], 'payroll_term_payment_event_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefit_events')->restrictOnDelete();
            $table->foreign(['actor_id', 'tenant_id'], 'payroll_term_payment_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['funding_account_id', 'tenant_id'], 'payroll_term_payment_account_fk')
                ->references(['id', 'tenant_id'])->on('finance_accounts')->restrictOnDelete();
            $table->foreign(['finance_journal_id', 'tenant_id'], 'payroll_term_payment_journal_fk')
                ->references(['id', 'tenant_id'])->on('finance_journal_entries')->restrictOnDelete();
            $table->foreign(['reversal_of_id', 'tenant_id'], 'payroll_term_payment_original_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefit_payments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_terminal_benefit_payments');
    }
};
