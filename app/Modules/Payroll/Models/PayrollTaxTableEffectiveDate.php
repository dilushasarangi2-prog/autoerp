<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Modules\Core\Models\TenantOwnedModel;

final class PayrollTaxTableEffectiveDate extends TenantOwnedModel
{
    protected $table = 'payroll_tax_table_effective_dates';

    public $timestamps = false;

    protected $fillable = ['tenant_id', 'effective_from'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['effective_from' => 'immutable_date:Y-m-d']);
    }
}
