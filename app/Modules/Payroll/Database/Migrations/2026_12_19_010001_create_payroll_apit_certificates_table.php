<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_apit_certificates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'pay_apit_cert_tenant_fk')->restrictOnDelete();
            $table->foreignId('organization_unit_id');
            $table->foreignId('employee_id');
            $table->foreignId('issued_by');
            $table->foreignId('delivered_by')->nullable();
            $table->foreignId('replaces_id')->nullable();
            $table->string('certificate_number', 32);
            $table->date('assessment_start');
            $table->date('signed_on');
            $table->date('due_on');
            $table->date('delivered_on')->nullable();
            $table->string('delivery_method', 24)->nullable();
            $table->text('delivery_reference')->nullable();
            $table->timestamp('delivery_recorded_at')->nullable();
            $table->unsignedInteger('row_version')->default(1);
            $table->longText('evidence');
            $table->string('file_key', 255);
            $table->char('file_checksum', 64);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['id', 'tenant_id'], 'pay_apit_cert_id_tenant_uk');
            $table->unique(['tenant_id', 'certificate_number'], 'pay_apit_cert_number_uk');
            $table->unique(['tenant_id', 'replaces_id'], 'pay_apit_cert_replaces_uk');
            $table->unique(['tenant_id', 'file_checksum'], 'pay_apit_cert_file_uk');
            $table->index(['employee_id', 'tenant_id', 'assessment_start'], 'pay_apit_cert_employee_year_ix');
            $table->index(['organization_unit_id', 'tenant_id', 'id'], 'pay_apit_cert_workspace_ix');
            $table->foreign(['organization_unit_id', 'tenant_id'], 'pay_apit_cert_workspace_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
            $table->foreign(['employee_id', 'tenant_id'], 'pay_apit_cert_employee_fk')
                ->references(['id', 'tenant_id'])->on('hr_employees')->restrictOnDelete();
            $table->foreign(['issued_by', 'tenant_id'], 'pay_apit_cert_issuer_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['delivered_by', 'tenant_id'], 'pay_apit_cert_delivery_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['replaces_id', 'tenant_id'], 'pay_apit_cert_replace_fk')
                ->references(['id', 'tenant_id'])->on('payroll_apit_certificates')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_apit_certificates');
    }
};
