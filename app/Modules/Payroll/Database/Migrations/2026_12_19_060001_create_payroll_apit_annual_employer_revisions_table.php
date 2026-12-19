<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_apit_annual_employer_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'pay_apit_year_tenant_fk')->restrictOnDelete();
            $table->foreignId('organization_unit_id');
            $table->foreignId('reviewed_by');
            $table->foreignId('replaces_id')->nullable();
            $table->date('assessment_start');
            $table->char('employer_key', 64);
            $table->unsignedInteger('row_version');
            $table->text('employer');
            $table->text('withdrawal_reason')->nullable();
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'pay_apit_year_id_tenant_uk');
            $table->unique(['tenant_id', 'replaces_id'], 'pay_apit_year_replaces_uk');
            $table->unique(['organization_unit_id', 'tenant_id', 'assessment_start', 'employer_key', 'row_version'], 'pay_apit_year_version_uk');
            $table->foreign(['organization_unit_id', 'tenant_id'], 'pay_apit_year_workspace_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
            $table->foreign(['reviewed_by', 'tenant_id'], 'pay_apit_year_reviewer_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['replaces_id', 'tenant_id'], 'pay_apit_year_prior_fk')
                ->references(['id', 'tenant_id'])->on('payroll_apit_annual_employer_revisions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_apit_annual_employer_revisions');
    }
};
