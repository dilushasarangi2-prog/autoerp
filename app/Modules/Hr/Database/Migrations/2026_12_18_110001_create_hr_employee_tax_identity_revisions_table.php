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
        Schema::create('hr_employee_tax_identity_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'hr_tax_ident_revisions_tenant_fk')->restrictOnDelete();
            $table->foreignId('employee_id');
            $table->foreignId('organization_unit_id');
            $table->foreignId('reviewed_by');
            $table->unsignedInteger('row_version');
            $table->text('identity')->nullable();
            $table->text('withdrawal_reason')->nullable();
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'hr_tax_ident_revisions_id_tenant_uk');
            $table->unique(['employee_id', 'tenant_id', 'row_version'], 'hr_tax_ident_revisions_version_uk');
            $table->foreign(['employee_id', 'tenant_id'], 'hr_tax_ident_revisions_employee_fk')
                ->references(['id', 'tenant_id'])->on('hr_employees')->restrictOnDelete();
            $table->foreign(['organization_unit_id', 'tenant_id'], 'hr_tax_ident_revisions_workspace_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
            $table->foreign(['reviewed_by', 'tenant_id'], 'hr_tax_ident_revisions_reviewer_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_employee_tax_identity_revisions');
    }
};
