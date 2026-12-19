<?php

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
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
        Schema::create('payroll_apit_payment_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained(indexName: 'pay_apit_payment_tenant_fk')->restrictOnDelete();
            $table->foreignId('employer_revision_id');
            $table->foreignId('reviewed_by');
            $table->foreignId('replaces_id')->nullable();
            $table->char('employer_tin', 9);
            $table->date('payment_month');
            $table->unsignedInteger('row_version');
            $table->decimal('regular_paid', 20, 6)->nullable();
            $table->decimal('terminal_paid', 20, 6)->nullable();
            $table->decimal('regular_matched', 20, 6)->nullable();
            $table->decimal('terminal_matched', 20, 6)->nullable();
            $table->text('evidence')->nullable();
            $table->text('withdrawal_reason')->nullable();
            $table->timestamp('created_at');

            $table->unique(['id', 'tenant_id'], 'pay_apit_payment_id_tenant_uk');
            $table->unique(['tenant_id', 'employer_tin', 'payment_month', 'row_version'], 'pay_apit_payment_version_uk');
            $table->unique(['tenant_id', 'replaces_id'], 'pay_apit_payment_replaces_uk');
            $table->foreign(['employer_revision_id', 'tenant_id'], 'pay_apit_payment_employer_fk')
                ->references(['id', 'tenant_id'])->on('payroll_apit_annual_employer_revisions')->restrictOnDelete();
            $table->foreign(['reviewed_by', 'tenant_id'], 'pay_apit_payment_reviewer_fk')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['replaces_id', 'tenant_id'], 'pay_apit_payment_prior_fk')
                ->references(['id', 'tenant_id'])->on('payroll_apit_payment_reviews')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_apit_payment_reviews');
    }
};
