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
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Enums\EmployeeAvailabilityStatus;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\Gender;
use Modules\Hr\Models\Concerns\ScopesHrTenant;
use Modules\User\Models\UserModel;

final class HrEmployee extends TenantOwnedModel
{
    use ScopesHrTenant;
    use SoftDeletes;

    public const DISPLAY_COLUMNS = 'id,employee_number,display_name';

    protected $table = 'hr_employees';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'tenant_id' => 'integer',
            'organization_unit_id' => 'integer',
            'user_id' => 'integer',
            'department_id' => 'integer',
            'designation_id' => 'integer',
            'employment_type_id' => 'integer',
            'reporting_manager_id' => 'integer',
            'joined_date' => 'date:Y-m-d',
            'resigned_date' => 'date:Y-m-d',
            'date_of_birth' => 'date:Y-m-d',
            'gender' => Gender::class,
            'status' => EmployeeStatus::class,
            'availability_status' => EmployeeAvailabilityStatus::class,
            'default_hourly_rate' => 'decimal:6',
            'default_daily_rate' => 'decimal:6',
            'default_service_rate' => 'decimal:6',
            'metadata' => 'array',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
        ]);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(HrDepartment::class, 'department_id');
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(HrDesignation::class, 'designation_id');
    }

    public function employmentType(): BelongsTo
    {
        return $this->belongsTo(HrEmploymentType::class, 'employment_type_id');
    }

    public function reportingManager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reporting_manager_id');
    }

    public function directReports(): HasMany
    {
        return $this->hasMany(self::class, 'reporting_manager_id');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(HrEmployeeContact::class, 'employee_id');
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(HrEmployeeAddress::class, 'employee_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(HrEmployeeDocument::class, 'employee_id');
    }

    public function taxIdentityRevisions(): HasMany
    {
        return $this->hasMany(HrEmployeeTaxIdentityRevision::class, 'employee_id');
    }

    public function currentTaxIdentityReview(): HasOne
    {
        return $this->taxIdentityRevisions()->one()->ofMany('row_version', 'max');
    }

    public function skillAssignments(): HasMany
    {
        return $this->hasMany(HrEmployeeSkillAssignment::class, 'employee_id');
    }

    public function certificationAssignments(): HasMany
    {
        return $this->hasMany(HrEmployeeCertificationAssignment::class, 'employee_id');
    }

    public function licenseAssignments(): HasMany
    {
        return $this->hasMany(HrEmployeeLicenseAssignment::class, 'employee_id');
    }

    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(HrSkill::class, 'hr_employee_skill_assignments', 'employee_id', 'skill_id')->withPivot(['id', 'proficiency_level', 'years_of_experience', 'is_primary'])->withTimestamps();
    }

    public function certifications(): BelongsToMany
    {
        return $this->belongsToMany(HrCertification::class, 'hr_employee_certification_assignments', 'employee_id', 'certification_id')->withPivot(['id', 'certificate_number', 'issued_date', 'expiry_date', 'status'])->withTimestamps();
    }

    public function licenses(): BelongsToMany
    {
        return $this->belongsToMany(HrLicense::class, 'hr_employee_license_assignments', 'employee_id', 'license_id')->withPivot(['id', 'license_number', 'issued_date', 'expiry_date', 'status'])->withTimestamps();
    }

    public function rates(): HasMany
    {
        return $this->hasMany(HrEmployeeRate::class, 'employee_id');
    }

    public function availabilities(): HasMany
    {
        return $this->hasMany(HrEmployeeAvailability::class, 'employee_id');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(HrEmployeeStatusHistory::class, 'employee_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'user_id');
    }

    public function shiftAssignments(): HasMany
    {
        return $this->hasMany(HrShiftAssignment::class, 'employee_id');
    }

    public function shiftRotationAssignments(): HasMany
    {
        return $this->hasMany(HrShiftRotationAssignment::class, 'employee_id');
    }

    public function requestedShiftSwaps(): HasMany
    {
        return $this->hasMany(HrShiftSwap::class, 'requester_employee_id');
    }

    public function receivedShiftSwaps(): HasMany
    {
        return $this->hasMany(HrShiftSwap::class, 'target_employee_id');
    }

    public function absentShiftReallocations(): HasMany
    {
        return $this->hasMany(HrShiftReallocation::class, 'absent_employee_id');
    }

    public function coverShiftReallocations(): HasMany
    {
        return $this->hasMany(HrShiftReallocation::class, 'cover_employee_id');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(HrAttendanceRecord::class, 'employee_id');
    }

    public function attendancePunches(): HasMany
    {
        return $this->hasMany(HrAttendancePunch::class, 'employee_id');
    }

    public function leaveBalances(): HasMany
    {
        return $this->hasMany(HrLeaveBalance::class, 'employee_id');
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(HrLeaveRequest::class, 'employee_id');
    }

    public function compOffClaims(): HasMany
    {
        return $this->hasMany(HrCompOffClaim::class, 'employee_id');
    }

    public function attendanceCredentials(): HasMany
    {
        return $this->hasMany(HrEmployeeAttendanceCredential::class, 'employee_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', EmployeeStatus::Active);
    }

    public function isEmployedOn(string $date): bool
    {
        return $this->employmentOverlaps($date, $date);
    }

    public function employmentOverlaps(?string $startDate, ?string $endDate): bool
    {
        $joinedDate = $this->joined_date?->toDateString();
        $resignedDate = $this->resigned_date?->toDateString();

        return ($endDate === null || $joinedDate === null || $joinedDate <= $endDate)
            && ($startDate === null || $resignedDate === null || $resignedDate >= $startDate);
    }

    public function scopeEmployedDuring(Builder $query, string $startDate, string $endDate): Builder
    {
        return $query->where(static fn (Builder $dates) => $dates->whereNull('joined_date')->orWhereDate('joined_date', '<=', $endDate))
            ->where(static fn (Builder $dates) => $dates->whereNull('resigned_date')->orWhereDate('resigned_date', '>=', $startDate));
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->active()->where('availability_status', EmployeeAvailabilityStatus::Available);
    }

    public function scopeAvailableForServiceAt(Builder $query, CarbonImmutable $instant): Builder
    {
        return $query->availableForWorkBetween($instant, $instant);
    }

    public function scopeAvailableForWorkBetween(Builder $query, CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        $query->active()->employedDuring($start->toDateString(), $start->toDateString());
        if (! $start->isSameDay($end)) {
            $query->employedDuring($end->toDateString(), $end->toDateString());
        }
        for ($day = $start->startOfDay(); $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            $this->requireDailyAvailability($query, $day->toDateString());
        }

        $storageStart = $start->setTimezone(date_default_timezone_get());
        $storageEnd = $end->setTimezone(date_default_timezone_get());

        return $query->whereDoesntHave('availabilities', static fn (Builder $entries) => $entries
            ->where('availability_status', '!=', EmployeeAvailabilityStatus::Available)
            ->where(static fn (Builder $bounds) => $bounds->whereNotNull('starts_at')->orWhereNotNull('ends_at'))
            ->where(static fn (Builder $bound) => $bound->whereNull('starts_at')->orWhere('starts_at', '<=', $storageEnd))
            ->where(static fn (Builder $bound) => $bound->whereNull('ends_at')->orWhere('ends_at', '>=', $storageStart)));
    }

    private function requireDailyAvailability(Builder $query, string $date): void
    {
        $latestDailyEntry = HrEmployeeAvailability::query()->select('id')
            ->whereColumn('employee_id', $this->qualifyColumn('id'))
            ->where('availability_date', $date)
            ->whereNull('starts_at')->whereNull('ends_at')
            ->orderByDesc('id')->limit(1);

        $query->where(fn (Builder $availability) => $availability
            ->whereHas('availabilities', static fn (Builder $entries) => $entries
                ->where('id', '=', $latestDailyEntry)->where('availability_status', EmployeeAvailabilityStatus::Available))
            ->orWhere(fn (Builder $ongoing) => $ongoing
                ->where($this->qualifyColumn('availability_status'), EmployeeAvailabilityStatus::Available)
                ->whereDoesntHave('availabilities', static fn (Builder $entries) => $entries->where('id', '=', $latestDailyEntry))));
    }
}
