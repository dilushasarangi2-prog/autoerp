<?php

declare(strict_types=1);

namespace Modules\Payroll\Enums;

enum TerminalBenefitScheduleEvidenceStatus: string
{
    case Missing = 'missing';
    case Current = 'current';
    case Stale = 'stale';
}
