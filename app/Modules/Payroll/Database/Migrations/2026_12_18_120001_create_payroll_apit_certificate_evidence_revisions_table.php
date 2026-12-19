<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_apit_certificate_evidence_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'pay_apit_evidence_tenant_fk')->restrictOnDelete();
            $table->foreignId('organization_unit_id');
            $table->foreignId('employee_id');
            $table->foreignId('reviewed_by');
            $table->date('assessment_start');
            $table->unsignedInteger('row_version');
            $table->mediumText('evidence')->nullable();
            $table->text('withdrawal_reason')->nullable();
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'pay_apit_evidence_id_tenant_uk');
            $table->unique(['employee_id', 'tenant_id', 'organization_unit_id', 'assessment_start', 'row_version'], 'pay_apit_evidence_version_uk');
            $table->foreign(['employee_id', 'tenant_id'], 'pay_apit_evidence_employee_fk')
                ->references(['id', 'tenant_id'])->on('hr_employees')->restrictOnDelete();
            $table->foreign(['organization_unit_id', 'tenant_id'], 'pay_apit_evidence_workspace_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
            $table->foreign(['reviewed_by', 'tenant_id'], 'pay_apit_evidence_reviewer_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_apit_certificate_evidence_revisions');
    }
};
