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

final class PayrollTerminalBenefitCreateRequest extends PayrollTerminalBenefitAssessmentRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'employee_id' => ['required', 'integer', 'min:1'],
            'assessment_reference' => ['required', 'string', 'max:120'],
            'non_cash_reference' => ['nullable', 'string', 'max:120'],
        ];
    }
}
