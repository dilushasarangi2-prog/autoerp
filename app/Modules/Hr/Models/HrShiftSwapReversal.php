<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Models;

use LogicException;
use Modules\Core\Models\TenantOwnedModel;

final class HrShiftSwapReversal extends TenantOwnedModel
{
    public $timestamps = false;

    protected $table = 'hr_shift_swap_reversals';

    protected $guarded = ['id'];

    protected $hidden = ['id', 'tenant_id', 'shift_swap_id', 'reversed_by'];

    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'requester_restored' => 'boolean',
            'target_restored' => 'boolean',
            'reversed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Approved shift swap reversals cannot be updated.');
        });
        static::deleting(static function (): never {
            throw new LogicException('Approved shift swap reversals cannot be deleted.');
        });
    }
}
