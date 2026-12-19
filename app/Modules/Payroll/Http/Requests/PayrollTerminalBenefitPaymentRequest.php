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

final class PayrollTerminalBenefitPaymentRequest extends PayrollRequest
{
    public function rules(): array
    {
        $rules = [
            'expected_version' => ['required', 'integer', 'min:1'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'reference' => ['required', 'string', 'max:120'],
        ];

        if ($this->route('payment') !== null) {
            return $rules + ['reason' => ['required', 'string', 'max:1000']];
        }

        return $rules + [
            'payable' => ['required', Rule::enum(TerminalBenefitPayable::class)],
            'amount' => ['required', ...PayrollTerminalBenefitAssessmentRequest::AMOUNT_RULES],
            'funding_account_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
