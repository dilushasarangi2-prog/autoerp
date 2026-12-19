<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_terminal_benefit_letter_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'pay_term_letter_share_tenant_fk')->restrictOnDelete();
            $table->foreignId('letter_id');
            $table->foreignId('recipient_id');
            $table->foreignId('shared_by');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['id', 'tenant_id'], 'pay_term_letter_share_id_tenant_uk');
            $table->unique(['letter_id', 'tenant_id', 'recipient_id'], 'pay_term_letter_share_recipient_uk');
            $table->index(['recipient_id', 'tenant_id', 'id'], 'pay_term_letter_share_recipient_ix');
            $table->foreign(['letter_id', 'tenant_id'], 'pay_term_letter_share_letter_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefit_letters')->restrictOnDelete();
            $table->foreign(['recipient_id', 'tenant_id'], 'pay_term_letter_share_recipient_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['shared_by', 'tenant_id'], 'pay_term_letter_share_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_terminal_benefit_letter_shares');
    }
};
