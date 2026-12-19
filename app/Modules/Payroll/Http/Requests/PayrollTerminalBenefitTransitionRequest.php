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

use Modules\Payroll\Enums\TerminalBenefitAction;

final class PayrollTerminalBenefitTransitionRequest extends PayrollRequest
{
    public function action(): TerminalBenefitAction
    {
        return TerminalBenefitAction::from($this->route('action'));
    }

    public function rules(): array
    {
        $date = ['required', 'date_format:Y-m-d'];
        $reference = ['required', 'string', 'max:120'];
        $reason = ['required', 'string', 'max:1000'];
        $amount = ['required', ...PayrollTerminalBenefitAssessmentRequest::AMOUNT_RULES];

        return ['expected_version' => ['required', 'integer', 'min:1']] + match ($this->action()) {
            TerminalBenefitAction::Approve => ['reason' => ['nullable', 'string', 'max:1000']],
            TerminalBenefitAction::Cancel => ['reason' => $reason],
            TerminalBenefitAction::Post => [
                'reference' => $reference,
                'funding_journal_id' => $this->route('uses_funding_receipt')
                    ? ['required_without_all:funding_journal_ids,funding_allocations', 'prohibits:funding_journal_ids,funding_allocations', 'integer', 'min:1']
                    : ['prohibited'],
                'funding_journal_ids' => $this->route('uses_funding_receipt')
                    ? ['required_without_all:funding_journal_id,funding_allocations', 'prohibits:funding_allocations', 'array', 'list', 'min:1']
                    : ['prohibited'],
                'funding_journal_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
                'funding_allocations' => $this->route('uses_funding_receipt')
                    ? ['required_without_all:funding_journal_id,funding_journal_ids', 'array', 'list', 'min:1']
                    : ['prohibited'],
                'funding_allocations.*' => ['required', 'array:journal_id,amount'],
                'funding_allocations.*.journal_id' => ['required', 'integer', 'distinct', 'min:1'],
                'funding_allocations.*.amount' => ['required', 'string', 'numeric', 'regex:/^\d{1,14}(?:\.\d{1,6})?$/D', 'gt:0'],
            ],
            TerminalBenefitAction::Direction => [
                'business_date' => $date,
                'direction_received_date' => $date,
                'direction_issued_date' => ['nullable', 'date_format:Y-m-d'],
                'reference' => $reference,
                'release_amount' => $amount,
                'remit_amount' => $amount,
            ],
            TerminalBenefitAction::Expiry => ['business_date' => $date, 'reference' => $reference],
            TerminalBenefitAction::Reverse, TerminalBenefitAction::ReverseResolution => ['business_date' => $date, 'reason' => $reason],
        };
    }
}
