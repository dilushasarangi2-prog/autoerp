<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_apit_certificate_publications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'pay_apit_portal_tenant_fk')->restrictOnDelete();
            $table->foreignId('certificate_id');
            $table->foreignId('recipient_id');
            $table->foreignId('published_by');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('acknowledged_at')->nullable();
            $table->date('acknowledged_on')->nullable();
            $table->unsignedInteger('row_version')->default(1);

            $table->unique(['id', 'tenant_id'], 'pay_apit_portal_id_tenant_uk');
            $table->unique(['certificate_id', 'tenant_id', 'recipient_id'], 'pay_apit_portal_recipient_uk');
            $table->index(['recipient_id', 'tenant_id', 'id'], 'pay_apit_portal_recipient_ix');
            $table->foreign(['certificate_id', 'tenant_id'], 'pay_apit_portal_certificate_fk')
                ->references(['id', 'tenant_id'])->on('payroll_apit_certificates')->restrictOnDelete();
            $table->foreign(['recipient_id', 'tenant_id'], 'pay_apit_portal_recipient_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['published_by', 'tenant_id'], 'pay_apit_portal_publisher_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_apit_certificate_publications');
    }
};
