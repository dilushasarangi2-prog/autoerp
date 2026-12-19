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

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Enums\EmployeeAvailabilityStatus;

final class HrEmployeeAvailability extends TenantOwnedModel
{
    protected $table = 'hr_employee_availabilities';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['tenant_id' => 'integer', 'organization_unit_id' => 'integer', 'employee_id' => 'integer', 'availability_date' => 'date:Y-m-d', 'availability_status' => EmployeeAvailabilityStatus::class, 'source_id' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime']);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'employee_id');
    }

    public function scopeDailyEntries(Builder $query): Builder
    {
        return $query->whereNotNull('availability_date')->whereNull('starts_at')->whereNull('ends_at');
    }

    public function scopeBlockingBetween(Builder $query, CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        $storageStart = $start->setTimezone(date_default_timezone_get());
        $storageEnd = $end->setTimezone(date_default_timezone_get());

        return $query->where('availability_status', '!=', EmployeeAvailabilityStatus::Available)
            ->where(static fn (Builder $bounds) => $bounds->whereNotNull('starts_at')->orWhereNotNull('ends_at'))
            ->where(static fn (Builder $bound) => $bound->whereNull('starts_at')->orWhere('starts_at', '<=', $storageEnd))
            ->where(static fn (Builder $bound) => $bound->whereNull('ends_at')->orWhere('ends_at', '>=', $storageStart));
    }
}
