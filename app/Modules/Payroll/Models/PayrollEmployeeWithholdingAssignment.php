<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Models\HrEmployee;

final class PayrollEmployeeWithholdingAssignment extends TenantOwnedModel
{
    protected $table = 'payroll_employee_withholding_assignments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'organization_unit_id' => 'integer',
            'employee_id' => 'integer',
            'tax_table_id' => 'integer',
            'effective_from' => 'immutable_date:Y-m-d',
            'effective_through' => 'immutable_date:Y-m-d',
        ]);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'employee_id');
    }

    public function taxTable(): BelongsTo
    {
        return $this->belongsTo(PayrollTaxTable::class, 'tax_table_id');
    }

    public function opening(): HasOne
    {
        return $this->hasOne(PayrollWithholdingOpening::class, 'assignment_id');
    }

    public function scopeEffectiveOn(Builder $query, string $date): Builder
    {
        return $query->where('effective_from', '<=', $date)
            ->where(fn (Builder $ends) => $ends->whereNull('effective_through')->orWhere('effective_through', '>=', $date));
    }
}
