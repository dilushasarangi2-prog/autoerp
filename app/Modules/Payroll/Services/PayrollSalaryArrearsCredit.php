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

use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\Models\PayrollTaxTable;
use Modules\Tenant\Models\TenantModel;

final class PayrollSalaryArrearsCredit
{
    private const EFFECTIVE_PAYOUT = '2024-01-01';

    private const MAX_TAX = '99999999999999.999999';

    public function __construct(private readonly DecimalMath $math, private readonly PayrollTaxService $tax) {}

    public function assess(
        PayrollTaxTable $table,
        string $payout,
        string $estimatedAnnualPay,
        string $estimatedAnnualTax,
        string $arrears,
        string $withholding,
        array $input,
    ): array {
        $currency = TenantModel::query()->with('baseCurrency')->findOrFail($table->tenant_id)->baseCurrency;
        if ($currency?->code !== 'LKR' || ! $currency->is_active || $currency->decimal_places !== 2
            || $table->withholdingBasis()->isEmployerPaid() || $payout < self::EFFECTIVE_PAYOUT) {
            throw ValidationException::withMessages(['lump_sum.arrears_credit' => 'Salary arrears credit requires an employee-paid APIT schedule, a qualifying payout date and active LKR base currency.']);
        }

        $yearStart = PayrollAssessmentYearWithholdingService::startsOn($payout);
        $periods = collect($input['prior_periods'])->map(fn (array $period): array => [
            'start_date' => $period['start_date'],
            'end_date' => $period['end_date'],
            'arrears' => $this->math->normalize((string) $period['arrears']),
            'taxable_pay' => $this->math->normalize((string) $period['taxable_pay']),
            'tax_withheld' => $this->math->normalize((string) $period['tax_withheld']),
            'recomputed_tax' => $this->math->normalize((string) $period['recomputed_tax']),
        ])->sortBy('start_date')->values();
        $end = null;
        foreach ($periods as $period) {
            if ($period['end_date'] < $period['start_date'] || $period['end_date'] >= $yearStart
                || $period['start_date'] <= ($end ?? '')
                || $period['end_date'] > PayrollAssessmentYearWithholdingService::endsOn(PayrollAssessmentYearWithholdingService::startsOn($period['start_date']))) {
                throw ValidationException::withMessages(['lump_sum.arrears_credit.prior_periods' => 'Enter separate periods within earlier assessment years, with no overlapping dates.']);
            }
            $end = $period['end_date'];
        }
        if (! $this->math->isPositive($arrears) || $this->math->compare($this->math->sum($periods->pluck('arrears')->all()), $arrears) !== 0) {
            throw ValidationException::withMessages(['lump_sum.arrears_credit.prior_periods' => 'Prior-period arrears must add up to the selected arrears amount.']);
        }

        $taxWithoutArrears = $this->tax->calculateUsingTable($table, $this->math->sub($estimatedAnnualPay, $arrears));
        $currentYearTax = $this->math->sub($estimatedAnnualTax, $taxWithoutArrears);
        $priorYearTax = $this->math->sub(
            $this->math->sum($periods->pluck('recomputed_tax')->all()),
            $this->math->sum($periods->pluck('tax_withheld')->all()),
        );
        if ($this->math->compare($this->math->abs($priorYearTax), self::MAX_TAX) > 0) {
            throw ValidationException::withMessages(['lump_sum.arrears_credit.prior_periods' => 'The total prior-year tax exceeds the supported amount. Review the worksheet figures.']);
        }
        $difference = $this->math->sub($currentYearTax, $priorYearTax);
        $credit = match (true) {
            ! $this->math->isPositive($difference) => $this->math->normalize('0'),
            $this->math->compare($difference, $withholding) > 0 => $withholding,
            default => $difference,
        };

        return [
            'worksheet_reference' => $input['worksheet_reference'],
            'prior_periods' => $periods->all(),
            'arrears_amount' => $this->math->normalize($arrears),
            'current_year_tax' => $currentYearTax,
            'prior_year_tax' => $priorYearTax,
            'withholding_before_credit' => $withholding,
            'credit' => $credit,
        ];
    }
}
