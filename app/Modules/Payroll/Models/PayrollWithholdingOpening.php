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

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\TenantOwnedModel;

final class PayrollWithholdingOpening extends TenantOwnedModel
{
    protected $table = 'payroll_withholding_openings';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'assignment_id' => 'integer',
            'covered_through' => 'immutable_date:Y-m-d',
            'taxable_pay' => 'decimal:6',
            'withheld' => 'decimal:6',
        ]);
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(PayrollEmployeeWithholdingAssignment::class, 'assignment_id');
    }
}
