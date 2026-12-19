<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_terminal_benefit_letters', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'pay_term_letter_tenant_fk')->restrictOnDelete();
            $table->foreignId('terminal_benefit_id');
            $table->foreignId('issued_by');
            $table->foreignId('replaces_id')->nullable();
            $table->string('number', 32);
            $table->unsignedInteger('benefit_version');
            $table->date('signed_on');
            $table->text('evidence');
            $table->string('file_key', 255);
            $table->char('file_checksum', 64);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['id', 'tenant_id'], 'pay_term_letter_id_tenant_uk');
            $table->unique(['tenant_id', 'number'], 'pay_term_letter_number_uk');
            $table->unique(['tenant_id', 'file_checksum'], 'pay_term_letter_checksum_uk');
            $table->unique(['replaces_id', 'tenant_id'], 'pay_term_letter_replaces_uk');
            $table->index(['terminal_benefit_id', 'tenant_id', 'id'], 'pay_term_letter_benefit_ix');
            $table->foreign(['terminal_benefit_id', 'tenant_id'], 'pay_term_letter_benefit_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefits')->restrictOnDelete();
            $table->foreign(['issued_by', 'tenant_id'], 'pay_term_letter_issuer_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['replaces_id', 'tenant_id'], 'pay_term_letter_replaces_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefit_letters')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_terminal_benefit_letters');
    }
};
