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
        Schema::create('hr_finalized_roster_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'hr_final_roster_day_tenant_fk')->restrictOnDelete();
            $table->foreignId('employee_id');
            $table->foreignId('organization_unit_id')->nullable();
            $table->foreignId('department_id')->nullable();
            $table->foreignId('shift_id')->nullable();
            $table->date('roster_date');
            $table->boolean('visible_in_roster');
            $table->json('schedule');
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'hr_final_roster_day_id_tenant_uk');
            $table->unique(['tenant_id', 'employee_id', 'roster_date'], 'hr_final_roster_day_employee_date_uk');
            $table->index(['tenant_id', 'organization_unit_id', 'roster_date'], 'hr_final_roster_day_workspace_date_ix');
            $table->foreign(['employee_id', 'tenant_id'], 'hr_final_roster_day_employee_fk')
                ->references(['id', 'tenant_id'])->on('hr_employees')->restrictOnDelete();
            $table->foreign(['organization_unit_id', 'tenant_id'], 'hr_final_roster_day_workspace_fk')
                ->references(['id', 'tenant_id'])->on('organization_units')->restrictOnDelete();
            $table->foreign(['department_id', 'tenant_id'], 'hr_final_roster_day_department_fk')
                ->references(['id', 'tenant_id'])->on('hr_departments')->restrictOnDelete();
            $table->foreign(['shift_id', 'tenant_id'], 'hr_final_roster_day_shift_fk')
                ->references(['id', 'tenant_id'])->on('hr_shifts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_finalized_roster_days');
    }
};
