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
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\Enums\PayrollTaxablePayBasis;
use Modules\Payroll\Enums\PayrollTaxCalculationMethod;
use Modules\Payroll\Enums\PayrollWithholdingBasis;
use Modules\Payroll\Models\Concerns\ScopesPayrollTenant;

final class PayrollTaxTable extends TenantOwnedModel
{
    use ScopesPayrollTenant;

    protected $table = 'payroll_tax_tables';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'tenant_id' => 'integer',
            'organization_unit_id' => 'integer',
            'effective_year' => 'integer',
            'standard_personal_relief' => 'decimal:6',
            'is_active' => 'boolean',
        ]);
    }

    public function brackets(): HasMany
    {
        return $this->hasMany(PayrollTaxBracket::class, 'tax_table_id')->orderBy('bracket_order');
    }

    public function calculationMethod(): PayrollTaxCalculationMethod
    {
        return $this->brackets->contains(fn (PayrollTaxBracket $bracket): bool => $bracket->fixedDeductionAmount() !== null)
            ? PayrollTaxCalculationMethod::WholeIncome
            : PayrollTaxCalculationMethod::Marginal;
    }

    public function calculationPolicy(): HasOne
    {
        return $this->hasOne(PayrollTaxCalculationPolicy::class, 'tax_table_id');
    }

    public function effectiveDate(): HasOne
    {
        return $this->hasOne(PayrollTaxTableEffectiveDate::class, 'tax_table_id');
    }

    public function employeeOnly(): HasOne
    {
        return $this->hasOne(PayrollEmployeeOnlyTaxTable::class, 'tax_table_id');
    }

    public function withholdingAssignments(): HasMany
    {
        return $this->hasMany(PayrollEmployeeWithholdingAssignment::class, 'tax_table_id');
    }

    public function startsOn(): string
    {
        return $this->effectiveDate?->effective_from->toDateString() ?? sprintf('%04d-01-01', $this->effective_year);
    }

    public function scopeStartingOn(Builder $query, string $date): Builder
    {
        return $query->where('effective_year', (int) substr($date, 0, 4))
            ->where(static function (Builder $tables) use ($date): void {
                $tables->whereRelation('effectiveDate', 'effective_from', $date);
                if (str_ends_with($date, '-01-01')) {
                    $tables->orWhereDoesntHave('effectiveDate');
                }
            });
    }

    public function scopeLatestEffectiveFirst(Builder $query): Builder
    {
        return $query->withMax('effectiveDate as dated_start', 'effective_from')
            ->orderByDesc('effective_year')->orderByDesc('dated_start')->orderByDesc('id');
    }

    public function withholdingBasis(): PayrollWithholdingBasis
    {
        return $this->calculationPolicy?->withholding_basis ?? PayrollWithholdingBasis::PayRun;
    }

    public function taxablePayBasis(): PayrollTaxablePayBasis
    {
        return $this->calculationPolicy?->taxable_pay_basis ?? PayrollTaxablePayBasis::AfterEmployeeContributions;
    }
}
