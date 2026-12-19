<?php

declare(strict_types=1);

namespace Modules\Payroll\DTOs;

final readonly class PayrollTaxAssessment
{
    /**
     * @param  array{threshold_from: string, threshold_to: ?string, rate_percentage: string, fixed_deduction: string}|null  $formula
     */
    public function __construct(
        public string $amount,
        public ?array $formula = null,
    ) {}
}
