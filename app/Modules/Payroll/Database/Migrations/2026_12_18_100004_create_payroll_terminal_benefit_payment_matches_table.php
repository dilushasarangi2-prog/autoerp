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
        Schema::create('payroll_terminal_benefit_payment_matches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'payroll_term_match_tenant_fk')->restrictOnDelete();
            $table->foreignId('payment_id');
            $table->foreignId('journal_id');
            $table->foreignId('liability_line_id');
            $table->foreignId('funding_line_id');
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'payroll_term_match_id_tenant_uk');
            $table->unique(['payment_id', 'tenant_id'], 'payroll_term_match_payment_uk');
            $table->foreign(['payment_id', 'tenant_id'], 'payroll_term_match_payment_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefit_payments')->restrictOnDelete();
            $table->foreign(['journal_id', 'tenant_id'], 'payroll_term_match_journal_fk')
                ->references(['id', 'tenant_id'])->on('finance_journal_entries')->restrictOnDelete();
            $table->foreign(['liability_line_id', 'tenant_id'], 'payroll_term_match_liability_fk')
                ->references(['id', 'tenant_id'])->on('finance_journal_lines')->restrictOnDelete();
            $table->foreign(['funding_line_id', 'tenant_id'], 'payroll_term_match_funding_fk')
                ->references(['id', 'tenant_id'])->on('finance_journal_lines')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_terminal_benefit_payment_matches');
    }
};
