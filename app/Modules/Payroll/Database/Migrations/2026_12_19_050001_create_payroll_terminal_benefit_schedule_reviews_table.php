<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_terminal_benefit_schedule_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'pay_term_sched_tenant_fk')->restrictOnDelete();
            $table->foreignId('terminal_benefit_id');
            $table->foreignId('employer_revision_id');
            $table->foreignId('identity_revision_id');
            $table->foreignId('reviewed_by');
            $table->unsignedInteger('row_version');
            $table->date('service_from');
            $table->text('evidence');
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'pay_term_sched_id_tenant_uk');
            $table->unique(['terminal_benefit_id', 'tenant_id', 'row_version'], 'pay_term_sched_version_uk');
            $table->foreign(['terminal_benefit_id', 'tenant_id'], 'pay_term_sched_benefit_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefits')->restrictOnDelete();
            $table->foreign(['employer_revision_id', 'tenant_id'], 'pay_term_sched_employer_fk')
                ->references(['id', 'tenant_id'])->on('payroll_terminal_benefit_employer_revisions')->restrictOnDelete();
            $table->foreign(['identity_revision_id', 'tenant_id'], 'pay_term_sched_ident_fk')
                ->references(['id', 'tenant_id'])->on('hr_employee_tax_identity_revisions')->restrictOnDelete();
            $table->foreign(['reviewed_by', 'tenant_id'], 'pay_term_sched_reviewer_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_terminal_benefit_schedule_reviews');
    }
};
