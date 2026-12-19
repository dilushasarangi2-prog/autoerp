<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Enums\PayrollPaymentMethod;
use Modules\Payroll\Models\Concerns\ScopesPayrollTenant;

final class PayrollEmployeeSalaryAssignment extends TenantOwnedModel
{
    use ScopesPayrollTenant;

    protected $table = 'payroll_employee_salary_assignments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'tenant_id' => 'integer',
            'organization_unit_id' => 'integer',
            'employee_id' => 'integer',
            'salary_structure_id' => 'integer',
            'base_salary' => 'decimal:6',
            'hourly_rate' => 'decimal:6',
            'payment_method' => PayrollPaymentMethod::class,
            'effective_from' => 'date:Y-m-d',
            'effective_to' => 'date:Y-m-d',
            'is_active' => 'boolean',
        ]);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'employee_id');
    }

    public function structure(): BelongsTo
    {
        return $this->belongsTo(PayrollSalaryStructure::class, 'salary_structure_id');
    }

    public function scopeEffectiveDuring(Builder $query, string $start, string $end): Builder
    {
        return $query->where('is_active', true)
            ->whereDate('effective_from', '<=', $end)
            ->where(static fn (Builder $dates) => $dates->whereNull('effective_to')->orWhereDate('effective_to', '>=', $start));
    }

    public function overlapsDates(string $start, string $end): bool
    {
        return $this->effective_from->toDateString() <= $end
            && ($this->effective_to === null || $this->effective_to->toDateString() >= $start);
    }

    public function coversDates(string $start, string $end): bool
    {
        return $this->effective_from->toDateString() <= $start
            && ($this->effective_to === null || $this->effective_to->toDateString() >= $end);
    }
}
