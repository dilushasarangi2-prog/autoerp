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

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\DTOs\PayrollTaxAssessment;
use Modules\Payroll\Enums\PayrollTaxCalculationMethod;
use Modules\Payroll\Models\PayrollTaxTable;

final class PayrollTaxService
{
    public function __construct(
        private readonly DecimalMath $math,
    ) {}

    /**
     * Calculate tax for taxable income.
     */
    public function calculateTax(int $tenantId, string $taxableIncome, int|string $year, ?int $workspaceId = null): string
    {
        return $this->calculatorForWorkspace($tenantId, $year, $workspaceId)($taxableIncome);
    }

    /** @return Closure(string): string */
    public function calculatorForWorkspace(int $tenantId, int|string $year, ?int $workspaceId): Closure
    {
        $resolved = false;
        $taxTable = null;

        return function (string $taxableIncome) use ($tenantId, $year, $workspaceId, &$resolved, &$taxTable): string {
            $zero = $this->math->normalize('0');
            if (! $this->math->isPositive($taxableIncome)) {
                return $zero;
            }

            if (! $resolved) {
                $taxTable = $this->applicableTable($tenantId, $year, $workspaceId);
                $resolved = true;
            }

            return $this->calculateUsingTable($taxTable, $taxableIncome);
        };
    }

    public function applicableTable(int $tenantId, int|string $year, ?int $workspaceId): ?PayrollTaxTable
    {
        $payoutDate = is_int($year) ? sprintf('%04d-01-01', $year) : $year;
        $applicable = PayrollTaxTable::query()
            ->with('effectiveDate')
            ->whereDoesntHave('employeeOnly')
            ->where('tenant_id', $tenantId)
            ->where('effective_year', '<=', (int) substr($payoutDate, 0, 4))
            ->where('is_active', true)
            ->where(fn (Builder $tables) => $tables->whereDoesntHave('effectiveDate')
                ->orWhereHas('effectiveDate', fn (Builder $dates) => $dates->where('effective_from', '<=', $payoutDate)))
            ->latestEffectiveFirst();
        $local = $workspaceId === null ? null : (clone $applicable)->where('organization_unit_id', $workspaceId)->first();
        $shared = $applicable->whereNull('organization_unit_id')->first();
        $taxTable = $local !== null && ($shared === null || $local->startsOn() >= $shared->startsOn()) ? $local : $shared;

        if ($taxTable === null) {
            return null;
        }
        $effectiveFrom = $taxTable->startsOn();
        if (PayrollTaxTable::query()->forTenant($tenantId)->where('organization_unit_id', $taxTable->organization_unit_id)
            ->whereDoesntHave('employeeOnly')
            ->startingOn($effectiveFrom)->where('is_active', true)->whereKeyNot($taxTable->id)->exists()) {
            throw ValidationException::withMessages(['tax_table' => "More than one tax table starts on {$effectiveFrom} in the same workspace."]);
        }
        $taxTable->load(['brackets.fixedDeduction', 'calculationPolicy']);
        $this->ensureBrackets($taxTable);

        return $taxTable;
    }

    public function ensureBrackets(PayrollTaxTable $taxTable): void
    {
        if ($taxTable->brackets->isEmpty()) {
            throw ValidationException::withMessages(['tax_table' => "Tax table {$taxTable->code} needs at least one tax bracket."]);
        }
    }

    public function calculateUsingTable(?PayrollTaxTable $taxTable, string $taxableIncome): string
    {
        return $this->assessUsingTable($taxTable, $taxableIncome)->amount;
    }

    public function assessUsingTable(?PayrollTaxTable $taxTable, string $taxableIncome): PayrollTaxAssessment
    {
        $zero = $this->math->normalize('0');
        if ($taxTable === null) {
            return new PayrollTaxAssessment($zero);
        }
        if ($taxTable->exists) {
            $taxTable->loadMissing('brackets.fixedDeduction');
        }
        if ($taxTable->calculationMethod() === PayrollTaxCalculationMethod::WholeIncome) {
            return $this->assessWholeIncome($taxTable, $this->math->isPositive($taxableIncome) ? $taxableIncome : $zero);
        }

        return new PayrollTaxAssessment($this->assessMarginal($taxTable, $taxableIncome));
    }

    private function assessWholeIncome(PayrollTaxTable $taxTable, string $taxableIncome): PayrollTaxAssessment
    {
        if ($this->math->compare($taxTable->standard_personal_relief ?? '0', '0') !== 0
            || $taxTable->brackets->contains(fn ($bracket) => $bracket->fixedDeductionAmount() === null)) {
            throw ValidationException::withMessages(['tax_table' => "Tax table {$taxTable->code} needs a fixed deduction for every bracket and zero personal relief."]);
        }

        foreach ($taxTable->brackets as $bracket) {
            $from = $bracket->threshold_from;
            $to = $bracket->threshold_to;
            if ($this->math->compare($taxableIncome, $from) <= 0
                && ! ($this->math->compare($taxableIncome, '0') === 0 && $this->math->compare($from, '0') === 0)) {
                continue;
            }
            if ($to !== null && $this->math->compare($taxableIncome, $to) > 0) {
                continue;
            }

            $fixed = $bracket->fixedDeductionAmount();
            $rate = $this->math->div($bracket->rate_percentage, '100');
            $amount = $this->math->sub($this->math->mul($taxableIncome, $rate), $fixed);

            return new PayrollTaxAssessment($this->math->isPositive($amount) ? $amount : $this->math->normalize('0'), [
                'threshold_from' => $from,
                'threshold_to' => $to,
                'rate_percentage' => $bracket->rate_percentage,
                'fixed_deduction' => $fixed,
            ]);
        }

        throw ValidationException::withMessages(['tax_table' => "Tax table {$taxTable->code} needs a bracket covering the taxable pay."]);
    }

    private function assessMarginal(PayrollTaxTable $taxTable, string $taxableIncome): string
    {
        $zero = $this->math->normalize('0');
        if (! $this->math->isPositive($taxableIncome)) {
            return $zero;
        }
        $netTaxable = $this->math->sub($taxableIncome, (string) $taxTable->standard_personal_relief);
        if (! $this->math->isPositive($netTaxable)) {
            return $zero;
        }

        $totalTax = $zero;

        foreach ($taxTable->brackets as $bracket) {
            $from = (string) $bracket->threshold_from;
            $to = $bracket->threshold_to !== null ? (string) $bracket->threshold_to : null;
            $rate = $this->math->div((string) $bracket->rate_percentage, '100', DecimalMath::SCALE);

            if ($this->math->compare($netTaxable, $from, DecimalMath::SCALE) <= 0) {
                // Income does not reach this bracket
                continue;
            }

            $remaining = $this->math->sub($netTaxable, $from, DecimalMath::SCALE);
            if ($to !== null) {
                $bracketCap = $this->math->sub($to, $from, DecimalMath::SCALE);
                $taxableInBracket = $this->math->compare($remaining, $bracketCap, DecimalMath::SCALE) <= 0
                    ? $remaining
                    : $bracketCap;
            } else {
                // Unbounded upper bracket
                $taxableInBracket = $remaining;
            }

            if ($this->math->compare($taxableInBracket, $zero, DecimalMath::SCALE) > 0) {
                $bracketTax = $this->math->mul($taxableInBracket, $rate, DecimalMath::SCALE);
                $totalTax = $this->math->add($totalTax, $bracketTax, DecimalMath::SCALE);
            }
        }

        return $totalTax;
    }
}
