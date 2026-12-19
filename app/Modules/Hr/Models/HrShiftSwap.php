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

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Enums\ShiftSwapStatus;
use Modules\Hr\Models\Concerns\ScopesHrTenant;
use Modules\User\Models\UserModel;

final class HrShiftSwap extends TenantOwnedModel
{
    use ScopesHrTenant;

    protected $table = 'hr_shift_swaps';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'tenant_id' => 'integer',
            'organization_unit_id' => 'integer',
            'requester_employee_id' => 'integer',
            'target_employee_id' => 'integer',
            'requester_shift_id' => 'integer',
            'target_shift_id' => 'integer',
            'swap_date' => 'date:Y-m-d',
            'target_swap_date' => 'date:Y-m-d',
            'status' => ShiftSwapStatus::class,
            'peer_actioned_at' => 'datetime',
            'manager_actioned_by' => 'integer',
            'manager_actioned_at' => 'datetime',
        ]);
    }

    public function requesterEmployee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'requester_employee_id');
    }

    public function targetEmployee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'target_employee_id');
    }

    public function requesterShift(): BelongsTo
    {
        return $this->belongsTo(HrShift::class, 'requester_shift_id');
    }

    public function targetShift(): BelongsTo
    {
        return $this->belongsTo(HrShift::class, 'target_shift_id');
    }

    public function managerActioner(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'manager_actioned_by');
    }

    public function schedule(): HasOne
    {
        return $this->hasOne(HrShiftSwapSchedule::class, 'shift_swap_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(HrShiftSwapReversal::class, 'shift_swap_id');
    }

    public function scopeEffectiveForSide(Builder $query, bool $requester): Builder
    {
        return $query->whereDoesntHave('reversal', static fn (Builder $reversals) => $reversals
            ->where($requester ? 'requester_restored' : 'target_restored', true));
    }

    /** @param list<int> $employeeIds */
    public function scopeForParticipantsOn(Builder $query, array $employeeIds, string $date): Builder
    {
        return $query->where(static fn (Builder $roles) => $roles
            ->where(static fn (Builder $requesters) => $requesters->whereIn('requester_employee_id', $employeeIds)->where('swap_date', $date)->effectiveForSide(true))
            ->orWhere(static fn (Builder $targets) => $targets->whereIn('target_employee_id', $employeeIds)->where('target_swap_date', $date)->effectiveForSide(false)));
    }
}
