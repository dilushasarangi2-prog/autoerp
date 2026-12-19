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

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\CalculatedLumpSumWithholding;
use Modules\Payroll\DTOs\PayrollLumpSumProjection;
use Modules\Payroll\Enums\PayrollTaxCalculationMethod;
use Modules\Payroll\Enums\PayrollWithholdingBasis;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollPayslipItem;
use Modules\Payroll\Models\PayrollTaxTable;

final class PayrollLumpSumWithholdingService
{
    public function __construct(
        private readonly PayrollAssessmentYearWithholdingService $year,
        private readonly PayrollTaxService $tax,
        private readonly DecimalMath $math,
        private readonly PayrollSalaryArrearsCredit $arrearsCredit,
    ) {}

    public function calculate(
        PayrollPayPeriod $period,
        int $payingWorkspace,
        HrEmployee $employee,
        string $currentLumpSum,
        PayrollLumpSumProjection $projection,
    ): CalculatedLumpSumWithholding {
        $payout = $period->payout_date->toDateString();
        $yearStart = $this->year::startsOn($payout);
        $table = PayrollTaxTable::query()->forTenant($period->tenant_id, $payingWorkspace)
            ->with(['calculationPolicy', 'effectiveDate', 'brackets.fixedDeduction'])
            ->where('is_active', true)->find($projection->taxTableId);
        if ($table === null || $table->startsOn() !== $yearStart
            || ! in_array($table->withholdingBasis(), [PayrollWithholdingBasis::AssessmentYear, PayrollWithholdingBasis::EmployerLumpSum], true)
            || $table->calculationMethod() !== PayrollTaxCalculationMethod::WholeIncome) {
            throw ValidationException::withMessages(['lump_sum.tax_table_id' => 'Choose an active assessment-year tax table for this payout date and paying scope.']);
        }
        $projectedPay = $this->math->normalize($projection->regularPay);
        $projectedTax = $this->math->normalize($projection->regularTax);
        $projectedLumpSum = $this->math->normalize($projection->lumpSumPay);
        if (min($this->math->compare($projectedPay, '0'), $this->math->compare($projectedTax, '0'), $this->math->compare($projectedLumpSum, '0')) < 0
            || $this->math->compare($projectedTax, $projectedPay) > 0) {
            throw ValidationException::withMessages(['lump_sum.projected_regular_tax' => 'Enter nonnegative projections. Projected regular withholding must fit within projected regular pay.']);
        }

        $payer = $projection->arrearsCredit === null ? $table->organization_unit_id : $payingWorkspace;
        $employerPaid = $table->withholdingBasis()->isEmployerPaid();
        $history = $this->year->history($period, [$employee->id])->get($employee->id, new Collection);
        $history->loadMissing(['items:id,payslip_id,item_type,item_code,amount,is_taxable', 'assessmentYearWithholding:payslip_id']);
        $paid = array_fill_keys(['paid_regular_pay', 'paid_regular_tax', 'paid_lump_sum_pay', 'paid_lump_sum_tax'], $this->math->normalize('0'));
        $priorArrearsCredits = $this->math->normalize('0');
        $sources = [];
        foreach ($history as $slip) {
            if ($payer !== null && $slip->organization_unit_id !== $payer) {
                if ($slip->organization_unit_id === null) {
                    $this->review('A historical payment has no paying workspace. Confirm its payer before calculating this assessment.');
                }

                continue;
            }
            if ($slip->payRun->period->payout_date->toDateString() > $payout) {
                continue;
            }
            $offCycle = $slip->payRun->pay_run_type->isOffCycle();
            $employerTax = $slip->items->firstWhere('item_code', PayrollPayslipItem::EMPLOYER_PAID_APIT);
            $pay = $this->year->historicalTaxablePay($slip, $employee);
            if ($offCycle && $slip->items->contains('item_type', PayslipItemType::ExcludedReimbursement)
                && $this->math->compare($pay, '0') === 0 && $this->math->compare($employerTax?->amount ?? $slip->tax_deduction, '0') === 0) {
                continue;
            }
            if (($employerTax !== null) !== $employerPaid) {
                $this->review("Payslip {$slip->payslip_number} used a different treatment for who pays APIT. Review the past tax before applying this schedule.");
            }
            if (! $offCycle && ($slip->assessmentYearWithholding !== null || $slip->items->contains(
                fn (PayrollPayslipItem $item) => $item->item_type === PayslipItemType::Adjustment && $item->is_taxable
            ))) {
                $this->review("Payslip {$slip->payslip_number} combines tax categories. Use a reviewed withholding amount with the reconciled breakdown.");
            }
            $payKey = $offCycle ? 'paid_lump_sum_pay' : 'paid_regular_pay';
            $taxKey = $offCycle ? 'paid_lump_sum_tax' : 'paid_regular_tax';
            $paid[$payKey] = $this->math->add($paid[$payKey], $pay);
            $taxPaid = $employerTax?->amount ?? $slip->tax_deduction;
            $paid[$taxKey] = $this->math->add($paid[$taxKey], $taxPaid);
            $priorArrearsCredits = $this->math->add($priorArrearsCredits, $slip->arrearsCredit?->credit ?? '0');
            $sources[] = ['source_payslip_id' => $slip->id, 'taxable_pay' => $pay, 'withheld' => $taxPaid];
        }

        $estimated = $this->math->sum([$paid['paid_regular_pay'], $paid['paid_lump_sum_pay'], $projectedPay, $projectedLumpSum, $currentLumpSum]);
        if ($this->math->compare($estimated, '99999999999999.999999') > 0) {
            $this->review('The estimated annual pay exceeds the supported amount.');
        }
        $annual = $this->tax->assessUsingTable($table, $estimated);
        $credits = $this->math->sum([$paid['paid_regular_tax'], $paid['paid_lump_sum_tax'], $projectedTax, $priorArrearsCredits]);
        $increment = $this->math->sub($annual->amount, $credits);
        $withholding = $this->math->isPositive($increment) ? $increment : $this->math->normalize('0');
        $arrearsCredit = $projection->arrearsCredit === null ? null : $this->arrearsCredit->assess(
            $table, $payout, $estimated, $annual->amount, $currentLumpSum, $withholding, $projection->arrearsCredit,
        );

        return new CalculatedLumpSumWithholding(
            $this->math->sub($withholding, $arrearsCredit['credit'] ?? '0'),
            $paid + [
                'tax_table_id' => $table->id,
                'tax_table_code' => $table->code,
                'payer_workspace_id' => $payer,
                'year_start' => $yearStart,
                'projected_regular_pay' => $projectedPay,
                'projected_regular_tax' => $projectedTax,
                'projected_lump_sum_pay' => $projectedLumpSum,
                'estimated_annual_pay' => $estimated,
                'estimated_annual_tax' => $annual->amount,
            ],
            $sources,
            $annual->formula,
            $employerPaid,
            $arrearsCredit,
        );
    }

    /** @param Collection<int, PayrollPayslip> $payslips */
    public function assertChronology(PayrollPayPeriod $period, Collection $payslips): void
    {
        $payout = $period->payout_date->toDateString();
        $later = PayrollPayslip::query()->where('tenant_id', $period->tenant_id)
            ->whereIn('employee_id', $payslips->pluck('employee_id'))->where('status', PayslipStatus::Paid)
            ->whereRelation('lumpSumWithholding', 'year_start', $this->year::startsOn($payout))
            ->whereHas('payRun.period', fn (Builder $periods) => $periods->where('payout_date', '>', $payout))
            ->with('lumpSumWithholding:payslip_id,payer_workspace_id')->get(['id', 'employee_id'])
            ->groupBy('employee_id');
        foreach ($payslips as $payslip) {
            if ($later->get($payslip->employee_id, new Collection)->contains(fn (PayrollPayslip $paid) => $paid->lumpSumWithholding->payer_workspace_id === null || $payslip->organization_unit_id === null
                || $paid->lumpSumWithholding->payer_workspace_id === $payslip->organization_unit_id)) {
                $this->review('A later payment already used a lump-sum withholding assessment. Reverse that payment before posting this payroll.');
            }
        }
    }

    private function review(string $guidance): never
    {
        throw ValidationException::withMessages(['withholding_history' => $guidance]);
    }
}
