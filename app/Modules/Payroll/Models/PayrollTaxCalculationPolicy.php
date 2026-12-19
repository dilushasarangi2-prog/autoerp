<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\Enums\PayrollTaxablePayBasis;
use Modules\Payroll\Enums\PayrollWithholdingBasis;

final class PayrollTaxCalculationPolicy extends TenantOwnedModel
{
    protected $table = 'payroll_tax_calculation_policies';

    public $timestamps = false;

    protected $fillable = ['tenant_id', 'withholding_basis', 'taxable_pay_basis'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'withholding_basis' => PayrollWithholdingBasis::class,
            'taxable_pay_basis' => PayrollTaxablePayBasis::class,
        ]);
    }
}
