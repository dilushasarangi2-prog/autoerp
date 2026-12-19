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

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\TenantOwnedModel;

final class PayrollPayPeriodWorkspaceClosure extends TenantOwnedModel
{
    public $timestamps = false;

    protected $table = 'payroll_pay_period_workspace_closures';

    protected $guarded = ['id'];

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPayPeriod::class, 'pay_period_id');
    }
}
