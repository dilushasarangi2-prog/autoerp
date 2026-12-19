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
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Models\HrEmployee;
use Modules\OrganizationUnit\Models\OrganizationUnitModel;
use Modules\Payroll\Enums\TerminalBenefitStatus;

final class PayrollTerminalBenefit extends TenantOwnedModel
{
    protected $table = 'payroll_terminal_benefits';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        self::updating(static function (self $benefit): void {
            if (array_diff(array_keys($benefit->getDirty()), ['status', 'row_version', 'updated_at']) !== []) {
                throw new LogicException('Terminal benefit assessment evidence is immutable.');
            }
        });

        self::deleting(static function (): never {
            throw new LogicException('Terminal benefit assessment records must be retained.');
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'termination_date' => 'immutable_date:Y-m-d',
            'retention_date' => 'immutable_date:Y-m-d',
            'direction_deadline' => 'immutable_date:Y-m-d',
            'inputs' => 'array',
            'assessment' => 'array',
            'row_version' => 'integer',
            'status' => TerminalBenefitStatus::class,
        ]);
    }

    public function scopeInWorkspace(Builder $query, int $tenantId, int $workspaceId): Builder
    {
        return $query->forTenant($tenantId)->where('organization_unit_id', $workspaceId);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'employee_id');
    }

    public function organizationUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationUnitModel::class, 'organization_unit_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PayrollTerminalBenefitEvent::class, 'terminal_benefit_id');
    }

    public function payments(): HasManyThrough
    {
        return $this->hasManyThrough(PayrollTerminalBenefitPayment::class, PayrollTerminalBenefitEvent::class, 'terminal_benefit_id', 'source_event_id');
    }

    public function letters(): HasMany
    {
        return $this->hasMany(PayrollTerminalBenefitLetter::class, 'terminal_benefit_id');
    }

    public function employerRevisions(): HasMany
    {
        return $this->hasMany(PayrollTerminalBenefitEmployerRevision::class, 'terminal_benefit_id');
    }

    public function employerEvidence(): HasOne
    {
        return $this->employerRevisions()->one()->ofMany('row_version', 'max');
    }

    public function employeeForFiling(): BelongsTo
    {
        return $this->employee()->withTrashed();
    }

    public function scheduleReviews(): HasMany
    {
        return $this->hasMany(PayrollTerminalBenefitScheduleReview::class, 'terminal_benefit_id');
    }

    public function scheduleEvidence(): HasOne
    {
        return $this->scheduleReviews()->one()->ofMany('row_version', 'max');
    }
}
