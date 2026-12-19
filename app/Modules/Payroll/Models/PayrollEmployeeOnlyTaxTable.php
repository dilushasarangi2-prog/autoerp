<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Modules\Core\Models\TenantOwnedModel;

final class PayrollEmployeeOnlyTaxTable extends TenantOwnedModel
{
    protected $table = 'payroll_employee_only_tax_tables';

    public $timestamps = false;

    protected $fillable = ['tenant_id'];
}
