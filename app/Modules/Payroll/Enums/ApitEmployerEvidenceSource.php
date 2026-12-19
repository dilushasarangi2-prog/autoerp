<?php

declare(strict_types=1);

namespace Modules\Payroll\Enums;

enum ApitEmployerEvidenceSource: string
{
    case Posting = 'posting';
    case Reviewed = 'reviewed';
}
