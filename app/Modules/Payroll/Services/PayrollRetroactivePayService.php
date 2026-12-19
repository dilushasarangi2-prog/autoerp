<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Payroll\Enums\AdjustmentStatus;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Tenant\Models\TenantModel;

final class PayrollRetroactivePayService
{
    private const AMOUNT_SCALE = 4;

    private const AMOUNT_INCREMENT = '0.0001';

    public function __construct(
        private readonly DecimalMath $math,
        private readonly PayrollProrationService $proration,
        private readonly EmployeeQueryService $employees,
    ) {}

    public function lookupEmployees(int $tenantId, ?int $workspaceId, string $search, int $perPage): LengthAwarePaginator
    {
        return $this->employees->lookupIdentityByIds(
            $tenantId, null, $this->paidBasicPayslips($tenantId, $workspaceId)->select('employee_id'), $search, $perPage,
        );
    }

    public function calculateSalaryArrears(
        int $tenantId,
        int $employeeId,
        string $effectiveFromDate,
        int $targetPayPeriodId,
        int $userId,
        ?int $workspaceId = null,
    ): ?PayrollAdjustment {
        return DB::transaction(function () use ($tenantId, $employeeId, $effectiveFromDate, $targetPayPeriodId, $userId, $workspaceId): ?PayrollAdjustment {
            $target = PayrollPayPeriod::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->findOrFail($targetPayPeriodId);
            $effectiveDate = CarbonImmutable::parse($effectiveFromDate)->startOfDay();
            $target->assertOpenForWorkspace($target->organization_unit_id ?? $workspaceId, 'target_pay_period_id');
            if ($effectiveDate->isAfter($target->period_start)) {
                throw ValidationException::withMessages(['effective_from_date' => 'The effective date must be on or before the start of the target pay period.']);
            }

            $baseCurrencyId = TenantModel::query()->whereKey($tenantId)->sharedLock()->firstOrFail(['base_currency_id'])->base_currency_id;
            $payingWorkspaceId = $target->organization_unit_id ?? $workspaceId;
            $paidBasic = $this->paidBasicPayslips($tenantId, $payingWorkspaceId);
            $employee = HrEmployee::query()->forTenant($tenantId)
                ->when($payingWorkspaceId !== null, fn ($employees) => $employees->where(fn ($visible) => $visible
                    ->where('organization_unit_id', $payingWorkspaceId)
                    ->orWhereNull('organization_unit_id')
                    ->orWhereIn('id', (clone $paidBasic)->select('employee_id'))))
                ->lockForUpdate()
                ->findOrFail($employeeId);

            $paidPayslips = $paidBasic
                ->whereBelongsTo($employee, 'employee')
                ->whereDate('period_end', '>=', $effectiveDate->toDateString())
                ->whereDate('period_end', '<', $target->period_start->toDateString())
                ->with([
                    'employmentSource',
                    'payRun:id,pay_period_id',
                    'payRun.period:id,cycle_type',
                    'structure' => fn ($structures) => $structures->withTrashed()->select(['id', 'currency_id']),
                    'retroactivePaySources' => fn ($sources) => $sources->with('dayAllocation')
                        ->whereHas('adjustment', fn ($adjustments) => $adjustments->whereIn('status', [AdjustmentStatus::Pending, AdjustmentStatus::Applied])),
                ])
                ->orderBy('period_start')->orderBy('id')
                ->sharedLock()
                ->get(['id', 'pay_run_id', 'salary_structure_id', 'payslip_number', 'base_salary', 'period_start', 'period_end', 'eligible_days', 'standard_days']);

            if ($paidPayslips->isEmpty()) {
                return null;
            }

            $payingWorkspaceId ??= $employee->organization_unit_id;
            $assignments = PayrollEmployeeSalaryAssignment::query()
                ->forTenant($tenantId, $payingWorkspaceId)
                ->whereBelongsTo($employee, 'employee')
                ->effectiveDuring($target->period_start->toDateString(), $target->period_end->toDateString())
                ->with('structure:id,cycle_type,currency_id')
                ->limit(2)->get(['id', 'salary_structure_id', 'base_salary']);
            if ($assignments->count() !== 1) {
                throw ValidationException::withMessages(['employee_id' => 'The employee needs one effective salary assignment in the paying workspace for the target pay period.']);
            }
            $assignment = $assignments->first();
            if ($assignment->structure?->cycle_type !== $target->cycle_type) {
                throw ValidationException::withMessages(['employee_id' => 'The salary assignment must use the same pay cycle as the target pay period.']);
            }
            if (! $assignment->structure->usesBaseCurrency($baseCurrencyId)) {
                throw ValidationException::withMessages(['employee_id' => 'Review the salary assignment in the tenant’s base currency before calculating arrears.']);
            }
            $newBaseSalary = (string) $assignment->base_salary;

            $total = '0.0000';
            $sources = [];
            $periodSummaries = [];
            foreach ($paidPayslips as $payslip) {
                if ($effectiveDate->isAfter($payslip->employmentSource?->effective_end ?? CarbonImmutable::parse($payslip->period_end))) {
                    continue;
                }
                if ($payslip->payRun?->period?->cycle_type !== $target->cycle_type) {
                    throw ValidationException::withMessages([
                        'target_pay_period_id' => "Payslip {$payslip->payslip_number} needs a matching pay cycle for automatic arrears. Review the original pay and use a reviewed adjustment if a payment is due.",
                    ]);
                }
                if ($payslip->structure?->usesBaseCurrency($baseCurrencyId) === false) {
                    throw ValidationException::withMessages([
                        'target_pay_period_id' => "Payslip {$payslip->payslip_number} used a different salary currency. Review the original payment and use a reviewed adjustment if payment is due.",
                    ]);
                }
                $days = $this->uncoveredDays($payslip, $newBaseSalary, $effectiveDate);
                if ($days === []) {
                    continue;
                }

                $newAmount = array_reduce($days, fn (string $sum, string $amount): string => $this->math->add($sum, $amount, self::AMOUNT_SCALE), '0.0000');
                $from = array_key_first($days);
                $through = array_key_last($days);
                $sources[] = ['details' => [
                    'tenant_id' => $tenantId,
                    'historical_payslip_id' => $payslip->id,
                    'covered_from' => $from,
                    'amount' => $newAmount,
                ], 'days' => $days];
                $total = $this->math->add($total, $newAmount, self::AMOUNT_SCALE);
                $periodSummaries[] = sprintf('%d days from %s through %s (+%s)', count($days), $from, $through, $newAmount);
            }

            if ($sources === []) {
                return null;
            }

            $adjustment = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $payingWorkspaceId,
                'employee_id' => $employeeId,
                'adjustment_type' => AdjustmentType::RetroPay,
                'amount' => $total,
                'effective_pay_period_id' => $targetPayPeriodId,
                'status' => AdjustmentStatus::Pending,
                'reason' => sprintf('Retroactive salary adjustment effective %s. %s', $effectiveDate->toDateString(), implode(', ', $periodSummaries)),
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);
            foreach ($sources as $source) {
                $adjustment->retroactivePaySources()->create($source['details'])->dayAllocation()->create([
                    'tenant_id' => $tenantId,
                    'amounts_by_date' => $source['days'],
                ]);
            }

            return $adjustment;
        });
    }

    /** @return Builder<PayrollPayslip> */
    private function paidBasicPayslips(int $tenantId, ?int $workspaceId): Builder
    {
        return PayrollPayslip::query()->forWorkspaceEvidence($tenantId, $workspaceId)
            ->where('status', PayslipStatus::Paid)->where('prorated_basic_salary', '>', 0);
    }

    /** @return array<string, string> */
    private function uncoveredDays(PayrollPayslip $payslip, string $newBaseSalary, CarbonImmutable $effectiveDate): array
    {
        $delta = $this->math->sub($newBaseSalary, (string) $payslip->base_salary);
        if ($this->math->compare($delta, '0') <= 0) {
            return [];
        }

        $periodStart = CarbonImmutable::parse($payslip->period_start);
        $periodEnd = CarbonImmutable::parse($payslip->period_end);
        $start = $payslip->employmentSource?->effective_start ?? $periodStart;
        $end = $payslip->employmentSource?->effective_end ?? $periodEnd;
        $this->assertHistoricalDays($payslip, $start, $end, $periodStart, $periodEnd);

        $entitlement = $this->proration->prorateAmount($delta, $payslip->eligible_days, $payslip->standard_days);
        $fullyPaidPeriod = $start->isSameDay($periodStart) && $end->isSameDay($periodEnd) && $payslip->eligible_days === $payslip->standard_days;
        $allocated = $this->allocatedDays($payslip, $end, $fullyPaidPeriod);
        $uncovered = [];
        $effectiveDay = $effectiveDate->toDateString();
        foreach ($this->spreadAcrossDays($entitlement, $start, $end) as $day => $amount) {
            if ($day < $effectiveDay) {
                continue;
            }
            $difference = $this->math->sub($amount, $allocated[$day] ?? '0.0000', self::AMOUNT_SCALE);
            if ($this->math->isPositive($difference)) {
                $uncovered[$day] = $difference;
            }
        }

        return $uncovered;
    }

    private function assertHistoricalDays(PayrollPayslip $payslip, CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $periodStart, CarbonImmutable $periodEnd): void
    {
        if (! $this->math->isPositive($payslip->eligible_days)
            || $this->math->compare($payslip->eligible_days, $payslip->standard_days) > 0
            || $start->isBefore($periodStart) || $end->isAfter($periodEnd) || $start->isAfter($end)
            || ($payslip->employmentSource === null && $payslip->eligible_days !== $payslip->standard_days)) {
            throw ValidationException::withMessages([
                'historical_payslips' => "Payslip {$payslip->payslip_number} has incomplete employment evidence. Review the original payroll records before recording arrears.",
            ]);
        }
    }

    /** @return array<string, string> */
    private function allocatedDays(PayrollPayslip $payslip, CarbonImmutable $end, bool $fullyPaidPeriod): array
    {
        $legacy = $payslip->retroactivePaySources->filter(static fn ($source) => $source->dayAllocation === null);
        $legacyStarts = $legacy->map(static fn ($source) => $source->covered_from->toDateString())->unique();
        if ($legacy->isNotEmpty() && (! $fullyPaidPeriod || $legacyStarts->count() > 1
            || $legacy->contains(static fn ($source) => $source->covered_from->isBefore($payslip->period_start) || $source->covered_from->isAfter($end)))) {
            throw ValidationException::withMessages([
                'historical_payslips' => "Earlier arrears for payslip {$payslip->payslip_number} need a date-by-date review before recording more.",
            ]);
        }

        $allocated = [];
        if ($legacy->isNotEmpty()) {
            $legacyAmount = $legacy->reduce(fn (string $sum, $source): string => $this->math->add($sum, $source->amount, self::AMOUNT_SCALE), '0.0000');
            $allocated = $this->spreadAcrossDays($legacyAmount, CarbonImmutable::parse($legacy->first()->covered_from), $end);
        }
        foreach ($payslip->retroactivePaySources as $source) {
            $days = $source->dayAllocation?->amounts_by_date ?? [];
            foreach ($days as $day => $amount) {
                $allocated[$day] = $this->math->add($allocated[$day] ?? '0.0000', $amount, self::AMOUNT_SCALE);
            }
        }

        return $allocated;
    }

    /** @return array<string, string> */
    private function spreadAcrossDays(string $amount, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $dayCount = (int) $start->diffInDays($end) + 1;
        $perDay = $this->math->div($amount, $dayCount, self::AMOUNT_SCALE);
        $remainder = $this->math->sub($amount, $this->math->mul($perDay, $dayCount, self::AMOUNT_SCALE), self::AMOUNT_SCALE);
        // Allocate the remainder in date order so an increase never reduces any established daily share.
        $extraDays = (int) $this->math->div($remainder, self::AMOUNT_INCREMENT, 0);
        $higherDay = $this->math->add($perDay, self::AMOUNT_INCREMENT, self::AMOUNT_SCALE);
        $days = [];
        for ($day = 1, $date = $start; $day <= $dayCount; $day++, $date = $date->addDay()) {
            $days[$date->toDateString()] = $day <= $extraDays ? $higherDay : $perDay;
        }

        return $days;
    }
}
