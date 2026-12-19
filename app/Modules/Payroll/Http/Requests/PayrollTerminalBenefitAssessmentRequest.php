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

class PayrollTerminalBenefitAssessmentRequest extends PayrollRequest
{
    public const AMOUNT_RULES = ['string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,2})?\z/'];

    public function rules(): array
    {
        $amount = self::AMOUNT_RULES;

        return [
            'termination_date' => ['required', 'date_format:Y-m-d'],
            'retention_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:termination_date'],
            'taxable_remuneration' => ['required', ...$amount],
            'commuted_pension' => ['nullable', ...$amount],
            'retiring_gratuity' => ['nullable', ...$amount],
            'approved_compensation' => ['nullable', ...$amount],
            'scheme_approval_reference' => ['nullable', 'string', 'max:120'],
            'unapproved_compensation' => ['nullable', ...$amount],
            'other_retirement_cash' => ['nullable', ...$amount],
            'retirement_non_cash' => ['nullable', ...$amount],
            'exempt_cash' => ['nullable', ...$amount],
        ];
    }

    public function messages(): array
    {
        return ['regex' => 'Enter a nonnegative amount in LKR with up to two decimal places.'];
    }
}
