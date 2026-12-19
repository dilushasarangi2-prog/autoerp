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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\Enums\PayrollCycleType;
use Modules\Payroll\Models\Concerns\ScopesPayrollTenant;

final class PayrollPayPeriod extends TenantOwnedModel
{
    use ScopesPayrollTenant;

    protected $table = 'payroll_pay_periods';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'tenant_id' => 'integer',
            'organization_unit_id' => 'integer',
            'cycle_type' => PayrollCycleType::class,
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'payout_date' => 'date:Y-m-d',
            'total_working_days' => 'integer',
            'is_closed' => 'boolean',
        ]);
    }

    public function payRuns(): HasMany
    {
        return $this->hasMany(PayrollPayRun::class, 'pay_period_id');
    }

    public function workspaceClosures(): HasMany
    {
        return $this->hasMany(PayrollPayPeriodWorkspaceClosure::class, 'pay_period_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PayrollPayPeriodEvent::class, 'pay_period_id');
    }

    public function scopeWithWorkspaceClosure(Builder $query, ?int $workspaceId): Builder
    {
        return $query->withExists(['workspaceClosures as workspace_is_closed' => fn (Builder $closures) => $closures
            ->when($workspaceId !== null, fn (Builder $scope) => $scope->where('organization_unit_id', $workspaceId))]);
    }

    public function scopeOpenForWorkspace(Builder $query, ?int $workspaceId): Builder
    {
        return $query->where('is_closed', false)
            ->whereDoesntHave('workspaceClosures', fn (Builder $closures) => $closures
                ->when($workspaceId !== null, fn (Builder $scope) => $scope->where('organization_unit_id', $workspaceId)));
    }

    public function assertOpenForWorkspace(?int $workspaceId, string $field = 'pay_period_id'): void
    {
        if ($this->is_closed || ($this->organization_unit_id === null && $this->workspaceClosures()
            ->when($workspaceId !== null, fn (Builder $scope) => $scope->where('organization_unit_id', $workspaceId))->sharedLock()->first(['id']) !== null)) {
            throw ValidationException::withMessages([$field => 'This pay period is closed. Choose an open period or reopen this one before continuing.']);
        }
    }
}
