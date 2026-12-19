<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Payroll\Enums\TerminalBenefitPayable;

final class PayrollTerminalBenefitMatchRequest extends PayrollRequest
{
    public function rules(): array
    {
        $evidence = [
            'expected_version' => ['required', 'integer', 'min:1'],
            'reference' => ['required', 'string', 'max:120'],
        ];

        return $this->route('payment') !== null
            ? $evidence + ['reason' => ['required', 'string', 'max:1000']]
            : $evidence + [
                'payable' => ['required', Rule::enum(TerminalBenefitPayable::class)],
                'amount' => ['required', ...PayrollTerminalBenefitAssessmentRequest::AMOUNT_RULES],
                'liability_line_id' => ['required', 'integer', 'min:1'],
                'funding_line_id' => ['sometimes', 'required', 'integer', 'min:1'],
            ];
    }
}
