<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Modules\Core\Models\TenantOwnedModel;

final class PayrollTaxBracketFixedDeduction extends TenantOwnedModel
{
    protected $table = 'payroll_tax_bracket_fixed_deductions';

    public $timestamps = false;

    protected $fillable = ['tenant_id', 'amount'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['amount' => 'decimal:6']);
    }
}
