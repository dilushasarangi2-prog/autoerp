<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\CalculatedWithholding;
use Modules\Payroll\Enums\PayrollTaxablePayBasis;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollPayslipItem;
use Modules\Payroll\Models\PayrollTaxTable;
use Modules\Payroll\Models\PayrollWithholdingOpening;

final class PayrollAssessmentYearWithholdingService
{
    private const ASSESSMENT_YEAR_START = '-04-01';

    public function __construct(private readonly PayrollTaxService $tax, private readonly DecimalMath $math) {}

    public static function startsOn(string $date): string
    {
        $year = (int) substr($date, 0, 4);

        return (substr($date, 4) < self::ASSESSMENT_YEAR_START ? $year - 1 : $year).self::ASSESSMENT_YEAR_START;
    }

    public static function endsOn(string $start): string
    {
        return CarbonImmutable::parse($start)->addYear()->subDay()->toDateString();
    }

    /** @param list<int> $employeeIds */
    public function history(PayrollPayPeriod $period, array $employeeIds): Collection
    {
        $start = self::startsOn($period->payout_date->toDateString());

        $history = $this->paidPayslips($period->tenant_id, $employeeIds)
            ->whereHas('payRun.period', fn (Builder $periods) => $periods->whereBetween('payout_date', [$start, self::endsOn($start)]))
            ->with([
                'payRun:id,pay_period_id,pay_run_type', 'payRun.period:id,payout_date',
                'withholdingSource:payslip_id,taxable_pay_basis,taxable_pay', 'employerPaidApit:id,payslip_id,amount',
                'arrearsCredit:payslip_id,credit',
            ])
            ->orderBy('id')
            ->get(['id', 'employee_id', 'organization_unit_id', 'pay_run_id', 'payslip_number', 'gross_pay', 'employee_statutory_deductions', 'tax_deduction']);
        $history->filter(fn (PayrollPayslip $slip) => $slip->withholdingSource === null)
            ->load('items:id,payslip_id,item_type,item_code,amount,is_taxable');

        return $history->groupBy('employee_id');
    }

    /** @param list<int> $employeeIds */
    public function paidAssessments(PayrollPayPeriod $period, array $employeeIds): Collection
    {
        return $this->paidPayslips($period->tenant_id, $employeeIds)
            ->whereRelation('assessmentYearWithholding', 'year_start', self::startsOn($period->payout_date->toDateString()))
            ->with(['assessmentYearWithholding', 'payRun:id,pay_period_id', 'payRun.period:id,payout_date'])
            ->get(['id', 'employee_id', 'pay_run_id'])
            ->groupBy('employee_id');
    }

    /** @param Collection<int, PayrollPayslip> $assessments */
    public function assertContinuedBasis(HrEmployee $employee, ?int $payer, string $payout, Collection $assessments): void
    {
        $overlapping = $assessments->filter(fn (PayrollPayslip $slip) => $this->overlapsPayer($payer, $slip->assessmentYearWithholding->payer_workspace_id));
        if ($overlapping->contains(fn (PayrollPayslip $slip) => $slip->payRun->period->payout_date->toDateString() > $payout)) {
            $this->review($employee, 'A later payment already used assessment-year withholding. Reverse the later payment before recalculating.');
        }
        if ($overlapping->isNotEmpty()) {
            $this->review($employee, 'Assessment-year withholding is already in use for this payer. Keep an assessment-year assignment through the end of March.');
        }
    }

    public function assertOpeningDoesNotOverlapPaidPayroll(int $tenantId, int $employeeId, PayrollTaxTable $table, string $coveredThrough): void
    {
        $payer = $table->organization_unit_id;
        $overlap = $this->paidPayslips($tenantId, [$employeeId])
            ->when($payer !== null, fn (Builder $slips) => $slips->where('organization_unit_id', $payer))
            ->whereHas('payRun.period', fn (Builder $periods) => $periods->whereBetween('payout_date', [$table->startsOn(), $coveredThrough]))
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['opening.covered_through' => 'The opening balance overlaps paid payroll. Enter a balance for dates outside this payroll history.']);
        }
    }

    /** @param Collection<int, PayrollPayslip> $payslips */
    public function assertOffCycleChronology(PayrollPayPeriod $period, Collection $payslips): void
    {
        $assessments = $this->paidAssessments($period, $payslips->pluck('employee_id')->all());
        foreach ($payslips as $payslip) {
            $later = $assessments->get($payslip->employee_id, new Collection)->contains(fn (PayrollPayslip $slip) => $this->overlapsPayer($payslip->organization_unit_id, $slip->assessmentYearWithholding->payer_workspace_id)
                && $slip->payRun->period->payout_date->toDateString() > $period->payout_date->toDateString());
            if ($later) {
                throw ValidationException::withMessages([
                    'withholding_history' => 'A later payment already used assessment-year withholding. Reverse that payment before posting this off-cycle payroll.',
                ]);
            }
        }
    }

    /**
     * @param  array{tax_table_id: ?int, withholding_assignment_id: ?int, tax_table_code: ?string, assessment_reference: ?string, taxable_pay_basis: string, taxable_pay: string}  $source
     * @param  Collection<int, PayrollPayslip>  $history
     * @param  Collection<int, PayrollPayslip>  $assessments
     */
    public function calculate(
        HrEmployee $employee,
        PayrollTaxTable $table,
        string $payout,
        string $taxable,
        array $source,
        ?PayrollWithholdingOpening $opening,
        Collection $history,
        Collection $assessments,
    ): CalculatedWithholding {
        $payer = $table->organization_unit_id;
        $start = self::startsOn($payout);
        if ($table->startsOn() !== $start || $table->taxablePayBasis() !== PayrollTaxablePayBasis::BeforeEmployeeContributions) {
            $this->review($employee, 'Assign an assessment-year schedule for this April-to-March year using taxable pay before contributions.');
        }

        $openingEvidence = [
            'opening_through' => $opening?->covered_through->toDateString(),
            'opening_taxable_pay' => $opening?->taxable_pay ?? $this->math->normalize('0'),
            'opening_withheld' => $opening?->withheld ?? $this->math->normalize('0'),
            'opening_reference' => $opening?->reference,
        ];
        if ($opening !== null && ($openingEvidence['opening_through'] < $start || $openingEvidence['opening_through'] >= $payout)) {
            $this->review($employee, 'The opening balance must end within the assessment year and before the payout date.');
        }
        foreach ($assessments as $slip) {
            $evidence = $slip->assessmentYearWithholding;
            if (! $this->overlapsPayer($payer, $evidence->payer_workspace_id)) {
                continue;
            }
            $recorded = $evidence->attributesToArray();
            $sameOpening = collect($openingEvidence)->every(fn ($value, $field) => $recorded[$field] === $value);
            if ($payer !== $evidence->payer_workspace_id || ! $sameOpening) {
                $this->review($employee, 'A paid assessment used a different payer or opening balance. Match that recorded evidence or reverse the affected payments before closing the review.');
            }
        }

        $cumulative = $this->math->add($openingEvidence['opening_taxable_pay'], $taxable);
        $priorWithheld = $openingEvidence['opening_withheld'];
        $arrearsCredits = $this->math->normalize('0');
        $sources = [];
        foreach ($history as $slip) {
            if ($payer !== null && $slip->organization_unit_id !== $payer) {
                if ($slip->organization_unit_id === null) {
                    $this->review($employee, 'A historical payment has no paying workspace. Review its payer before running an assessment for this workspace.');
                }

                continue;
            }
            $paidOn = $slip->payRun->period->payout_date->toDateString();
            if ($paidOn > $payout) {
                $this->review($employee, 'A payment with a later payout date is already posted in this assessment year. Reverse the later payment before recalculating.');
            }
            if ($opening !== null && $paidOn <= $openingEvidence['opening_through']) {
                $this->review($employee, 'The opening balance covers dates with paid payroll in this system. Correct the opening record to avoid counting those payments twice.');
            }

            if ($slip->employerPaidApit !== null) {
                $this->review($employee, 'An earlier payment used employer-paid APIT. Review the tax benefit and remittance before applying ordinary cumulative withholding.');
            }

            $paidTaxable = $this->historicalTaxablePay($slip, $employee);
            $cumulative = $this->math->add($cumulative, $paidTaxable);
            $priorWithheld = $this->math->add($priorWithheld, $slip->tax_deduction);
            $arrearsCredits = $this->math->add($arrearsCredits, $slip->arrearsCredit?->credit ?? '0');
            $sources[] = ['source_payslip_id' => $slip->id, 'taxable_pay' => $paidTaxable, 'withheld' => $slip->tax_deduction];
        }

        $assessment = $this->tax->assessUsingTable($table, $cumulative);
        $amount = $this->math->sub($assessment->amount, $this->math->add($priorWithheld, $arrearsCredits));

        return new CalculatedWithholding(
            $this->math->isPositive($amount) ? $amount : $this->math->normalize('0'),
            $taxable,
            $source,
            formula: $assessment->formula,
            annualEvidence: $openingEvidence + [
                'payer_workspace_id' => $payer,
                'year_start' => $start,
                'cumulative_taxable_pay' => $cumulative,
                'withheld_before' => $priorWithheld,
                'tax_due' => $assessment->amount,
            ],
            annualSources: $sources,
        );
    }

    public function historicalTaxablePay(PayrollPayslip $slip, HrEmployee $employee): string
    {
        $source = $slip->withholdingSource;
        if ($source !== null) {
            return $source->taxable_pay_basis === PayrollTaxablePayBasis::BeforeEmployeeContributions
                ? $source->taxable_pay : $this->math->add($source->taxable_pay, $slip->employee_statutory_deductions);
        }

        $items = $slip->items;
        $reimbursements = $items->where('item_type', PayslipItemType::ExcludedReimbursement);
        if ($slip->payRun->pay_run_type->isOffCycle()) {
            $eligible = $items->where('item_type', PayslipItemType::Adjustment)->where('is_taxable', true);
            $taxable = $this->math->sum($eligible->pluck('amount'));
            if ($items->contains('item_code', PayrollPayslipItem::OFF_CYCLE_TAX)
                && $this->math->compare($this->math->add($taxable, $this->math->sum($reimbursements->pluck('amount'))), $slip->gross_pay) === 0) {
                return $taxable;
            }
        } else {
            $earnings = $items->filter(fn (PayrollPayslipItem $item) => in_array($item->item_type, [PayslipItemType::Earning, PayslipItemType::Allowance, PayslipItemType::Overtime], true)
                || ($item->item_type === PayslipItemType::Adjustment && $item->is_taxable));
            if ($earnings->contains('item_code', 'BASIC')
                && $this->math->compare($this->math->sum($earnings->concat($reimbursements)->pluck('amount')), $slip->gross_pay) === 0) {
                $attendance = $items->where('item_type', PayslipItemType::Deduction)
                    ->whereIn('item_code', [PayrollPayslipItem::UNPAID_LEAVE, PayrollPayslipItem::ABSENCE_DEDUCTION]);

                $taxableBenefits = $items->where('item_type', PayslipItemType::NonCashBenefit)->where('is_taxable', true);
                $taxableIncome = $this->math->sum($earnings->where('is_taxable', true)->concat($taxableBenefits)->pluck('amount'));

                return $this->math->sub($taxableIncome, $this->math->sum($attendance->pluck('amount')));
            }
        }

        $this->review($employee, "Payslip {$slip->payslip_number} has incomplete taxable-pay evidence. Reconcile the historical payment before continuing.");
    }

    /** @param list<int> $employeeIds */
    private function paidPayslips(int $tenantId, array $employeeIds): Builder
    {
        return PayrollPayslip::query()->where('tenant_id', $tenantId)
            ->whereIn('employee_id', $employeeIds)->where('status', PayslipStatus::Paid);
    }

    private function overlapsPayer(?int $left, ?int $right): bool
    {
        return $left === null || $right === null || $left === $right;
    }

    private function review(HrEmployee $employee, string $guidance): never
    {
        throw ValidationException::withMessages([
            'withholding_history' => "Review withholding for employee {$employee->employee_number}. {$guidance}",
        ]);
    }
}
