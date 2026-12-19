<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\DTOs;

final readonly class PayrollLumpSumProjection
{
    public function __construct(
        public int $taxTableId,
        public string $regularPay,
        public string $regularTax,
        public string $lumpSumPay,
        public ?array $arrearsCredit = null,
    ) {}
}
