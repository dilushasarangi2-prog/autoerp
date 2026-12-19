<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_pay_run_employer_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'pay_employer_rev_tenant_fk')->restrictOnDelete();
            $table->foreignId('pay_run_id');
            $table->foreignId('recorded_by');
            $table->unsignedInteger('row_version');
            $table->date('payout_date');
            $table->date('observed_on');
            $table->string('source', 24);
            $table->text('employer');
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'pay_employer_rev_id_tenant_uk');
            $table->unique(['pay_run_id', 'tenant_id', 'row_version'], 'pay_employer_rev_version_uk');
            $table->foreign(['pay_run_id', 'tenant_id'], 'pay_employer_rev_run_fk')
                ->references(['id', 'tenant_id'])->on('payroll_pay_runs')->restrictOnDelete();
            $table->foreign(['recorded_by', 'tenant_id'], 'pay_employer_rev_actor_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_pay_run_employer_revisions');
    }
};
