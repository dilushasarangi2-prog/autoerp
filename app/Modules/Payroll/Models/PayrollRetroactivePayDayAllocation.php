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

final class PayrollRetroactivePayDayAllocation extends TenantOwnedModel
{
    public $timestamps = false;

    protected $table = 'payroll_retroactive_pay_day_allocations';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        $immutable = static function (): never {
            throw new LogicException('A recorded retroactive day allocation cannot be edited or deleted.');
        };
        self::updating($immutable);
        self::deleting($immutable);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'tenant_id' => 'integer',
            'retroactive_pay_source_id' => 'integer',
            'amounts_by_date' => 'array',
        ]);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(PayrollRetroactivePaySource::class, 'retroactive_pay_source_id');
    }
}
