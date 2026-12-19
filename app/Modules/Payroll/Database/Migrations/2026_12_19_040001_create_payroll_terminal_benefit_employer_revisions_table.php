<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_terminal_benefit_employer_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'pay_term_payer_tenant_fk')->restrictOnDelete();
            $table->foreignId('terminal_benefit_id');
            $table->foreignId('recorded_by');
            $table->unsignedInteger('row_version');
            $table->char('employer_tin', 9);
            $table->text('employer');
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'pay_term_payer_id_tenant_uk');
            $table->unique(['terminal_benefit_id', 'tenant_id', 'row_version'], 'pay_term_payer_version_uk');
            $table->index(['tenant_id', 'employer_tin', 'terminal_benefit_id'], 'pay_term_payer_tin_ix');
            $table->foreign(['terminal_benefit_id', 'tenant_id'], 'pay_term_payer_benefit_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefits')->restrictOnDelete();
            $table->foreign(['recorded_by', 'tenant_id'], 'pay_term_payer_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_terminal_benefit_employer_revisions');
    }
};
