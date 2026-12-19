<?php

declare(strict_types=1);

namespace Modules\Payroll\Enums;

enum ApitEmploymentClassification: string
{
    case Primary = 'primary';
    case Secondary = 'secondary';
}
