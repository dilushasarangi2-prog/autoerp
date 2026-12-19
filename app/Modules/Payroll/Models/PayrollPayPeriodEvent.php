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
use Modules\User\Models\UserModel;

final class PayrollPayPeriodEvent extends TenantOwnedModel
{
    public $timestamps = false;

    protected $table = 'payroll_pay_period_events';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        $immutable = static function (): never {
            throw new LogicException('Payroll period events cannot be changed or deleted.');
        };
        self::updating($immutable);
        self::deleting($immutable);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'is_closed' => 'boolean',
            'occurred_at' => 'immutable_datetime',
        ]);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPayPeriod::class, 'pay_period_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'actor_id');
    }
}
