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
use Modules\Hr\DTOs\ShiftHoursData;

final class HrShiftSwapSchedule extends TenantOwnedModel
{
    protected $table = 'hr_shift_swap_schedules';

    protected $guarded = ['id'];

    protected $hidden = ['id', 'tenant_id', 'shift_swap_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'requester_ends_next_day' => 'boolean',
            'target_ends_next_day' => 'boolean',
        ]);
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Requested shift swap hours cannot be changed.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Requested shift swap hours cannot be deleted.');
        });
    }

    public function requesterHours(): ShiftHoursData
    {
        return new ShiftHoursData($this->requester_start_time, $this->requester_end_time, $this->requester_ends_next_day);
    }

    public function targetHours(): ShiftHoursData
    {
        return new ShiftHoursData($this->target_start_time, $this->target_end_time, $this->target_ends_next_day);
    }
}
