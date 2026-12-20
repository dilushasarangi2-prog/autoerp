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
use Modules\VehicleRental\Constants\AgreementFields;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicle_rental_agreement_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', indexName: 'vraa_tenant_fk')->restrictOnDelete();
            $table->foreignId('organization_unit_id');
            $table->foreignId('customer_agreement_id')->nullable();
            $table->foreignId('owner_agreement_id')->nullable();
            $table->foreignId('running_chart_id')->nullable();
            $table->foreignId('vehicle_use_id')->nullable();
            $table->foreignId('vehicle_id')->nullable();
            $table->foreignId('driver_employee_id')->nullable();
            $table->foreignId('incident_id')->nullable();
            $table->foreignId('invoice_id')->nullable();
            $table->string('party_scope', 16)->default('customer');
            $table->char('correlation_group_id', 36)->nullable();
            $table->string('adjustment_type', 32);
            $table->string('category', 64);
            $table->string('status', 32)->default('draft');
            $table->date('business_date')->nullable();
            $table->decimal('amount', AgreementFields::DECIMAL_PRECISION, AgreementFields::DECIMAL_SCALE);
            $table->decimal('original_amount', AgreementFields::DECIMAL_PRECISION, AgreementFields::DECIMAL_SCALE);
            $table->decimal('tax_amount', AgreementFields::DECIMAL_PRECISION, AgreementFields::DECIMAL_SCALE)->default(0);
            $table->text('reason');
            $table->foreignId('authorized_by_user_id')->nullable();
            $table->dateTime('authorized_at')->nullable();
            $table->foreignId('actor_id');
            $table->unsignedBigInteger('row_version')->default(AgreementFields::INITIAL_VERSION);
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'vraa_tenant_uk');
            $table->index(['tenant_id', 'organization_unit_id', 'status'], 'vraa_context_ix');
            $table->index(['customer_agreement_id', 'tenant_id'], 'vraa_customer_ix');
            $table->index(['owner_agreement_id', 'tenant_id'], 'vraa_owner_ix');
            $table->index(['running_chart_id', 'tenant_id'], 'vraa_chart_ix');
            $table->index(['vehicle_use_id', 'tenant_id'], 'vraa_use_ix');
            $table->index(['vehicle_id', 'tenant_id'], 'vraa_veh_ix');
            $table->index(['driver_employee_id', 'tenant_id'], 'vraa_drv_ix');
            $table->index(['incident_id', 'tenant_id'], 'vraa_inc_ix');
            $table->index(['tenant_id', 'business_date'], 'vraa_bdate_ix');
            $table->index(['tenant_id', 'correlation_group_id'], 'vraa_corr_ix');
            $table->index(['invoice_id', 'tenant_id'], 'vraa_invoice_ix');

            $table->foreign(['organization_unit_id', 'tenant_id'], 'vraa_org_fk')
                ->references(['id', 'tenant_id'])
                ->on('organization_units')
                ->restrictOnDelete();
            $table->foreign(['customer_agreement_id', 'tenant_id'], 'vraa_customer_fk')
                ->references(['id', 'tenant_id'])
                ->on('vehicle_rental_customer_agreements')
                ->restrictOnDelete();
            $table->foreign(['owner_agreement_id', 'tenant_id'], 'vraa_owner_fk')
                ->references(['id', 'tenant_id'])
                ->on('vehicle_rental_owner_agreements')
                ->restrictOnDelete();
            $table->foreign(['running_chart_id', 'tenant_id'], 'vraa_chart_fk')
                ->references(['id', 'tenant_id'])
                ->on('vehicle_rental_running_charts')
                ->restrictOnDelete();
            $table->foreign(['vehicle_use_id', 'tenant_id'], 'vraa_use_fk')
                ->references(['id', 'tenant_id'])
                ->on('vehicle_rental_uses')
                ->restrictOnDelete();
            $table->foreign(['vehicle_id', 'tenant_id'], 'vraa_veh_fk')
                ->references(['id', 'tenant_id'])
                ->on('vehicles')
                ->restrictOnDelete();
            $table->foreign(['driver_employee_id', 'tenant_id'], 'vraa_drv_fk')
                ->references(['id', 'tenant_id'])
                ->on('hr_employees')
                ->restrictOnDelete();
            $table->foreign(['incident_id', 'tenant_id'], 'vraa_inc_fk')
                ->references(['id', 'tenant_id'])
                ->on('vehicle_rental_incidents')
                ->restrictOnDelete();
            $table->foreign(['invoice_id', 'tenant_id'], 'vraa_invoice_fk')
                ->references(['id', 'tenant_id'])
                ->on('invoices')
                ->restrictOnDelete();
            $table->foreign(['actor_id', 'tenant_id'], 'vraa_actor_fk')
                ->references(['id', 'tenant_id'])
                ->on('users')
                ->restrictOnDelete();
            $table->foreign(['authorized_by_user_id', 'tenant_id'], 'vraa_auth_user_fk')
                ->references(['id', 'tenant_id'])
                ->on('users')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_rental_agreement_adjustments');
    }
};
