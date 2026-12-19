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
        Schema::create('payroll_apit_remittances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'payroll_apit_remit_tenant_fk')->restrictOnDelete();
            $table->foreignId('payslip_id');
            $table->foreignId('journal_id');
            $table->foreignId('liability_line_id');
            $table->foreignId('funding_line_id');
            $table->foreignId('actor_id');
            $table->foreignId('removal_of_id')->nullable();
            $table->date('remittance_date');
            $table->decimal('amount', 20, 6);
            $table->string('reference', 120);
            $table->text('removal_reason')->nullable();
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'payroll_apit_remit_identity_uk');
            $table->unique(['removal_of_id', 'tenant_id'], 'payroll_apit_remit_removal_uk');
            $table->index(['payslip_id', 'tenant_id'], 'payroll_apit_remit_payslip_ix');
            $table->index(['journal_id', 'tenant_id'], 'payroll_apit_remit_journal_ix');
            $table->foreign(['payslip_id', 'tenant_id'], 'payroll_apit_remit_payslip_fk')
                ->references(['id', 'tenant_id'])->on('payroll_payslips')->restrictOnDelete();
            $table->foreign(['journal_id', 'tenant_id'], 'payroll_apit_remit_journal_fk')
                ->references(['id', 'tenant_id'])->on('finance_journal_entries')->restrictOnDelete();
            $table->foreign(['liability_line_id', 'tenant_id'], 'payroll_apit_remit_debit_fk')
                ->references(['id', 'tenant_id'])->on('finance_journal_lines')->restrictOnDelete();
            $table->foreign(['funding_line_id', 'tenant_id'], 'payroll_apit_remit_credit_fk')
                ->references(['id', 'tenant_id'])->on('finance_journal_lines')->restrictOnDelete();
            $table->foreign(['actor_id', 'tenant_id'], 'payroll_apit_remit_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['removal_of_id', 'tenant_id'], 'payroll_apit_remit_removal_fk')
                ->references(['id', 'tenant_id'])->on('payroll_apit_remittances')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_apit_remittances');
    }
};
