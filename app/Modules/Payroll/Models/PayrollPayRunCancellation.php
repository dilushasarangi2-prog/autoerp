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
use LogicException;
use Modules\Core\Models\TenantOwnedModel;

final class PayrollPayRunCancellation extends TenantOwnedModel
{
    public $timestamps = false;

    protected $table = 'payroll_pay_run_cancellations';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();
        $immutable = static function (): never {
            throw new LogicException('Payroll run cancellations cannot be changed or deleted.');
        };
        self::updating($immutable);
        self::deleting($immutable);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['cancelled_at' => 'immutable_datetime']);
    }

    public function payRun(): BelongsTo
    {
        return $this->belongsTo(PayrollPayRun::class, 'pay_run_id');
    }
}
