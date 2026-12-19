<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\Enums\TerminalBenefitAction;
use Modules\Payroll\Enums\TerminalBenefitPayable;
use Modules\Payroll\Enums\TerminalBenefitStatus;
use Modules\Payroll\Models\PayrollTerminalBenefit;

final class PayrollTerminalBenefitLetterEvidence
{
    public function __construct(
        private readonly PayrollTerminalBenefitPaymentService $payments,
        private readonly TimezoneResolverInterface $timezones,
        private readonly DecimalMath $math,
    ) {}

    public function forSigning(PayrollTerminalBenefit $benefit, array $details): array
    {
        if (! in_array($benefit->status, [TerminalBenefitStatus::Posted, TerminalBenefitStatus::Resolved], true)) {
            throw ValidationException::withMessages(['assessment' => 'Post the benefit before preparing an employer letter.']);
        }

        $payer = $benefit->employerEvidence()->first();
        if ($payer === null) {
            throw ValidationException::withMessages(['employer' => 'Record evidence of the legal employer responsible for this terminal benefit.']);
        }

        $benefit->load(['events.directionEvidence', 'payments']);
        $earliest = max(
            $benefit->retention_date->toDateString(),
            $benefit->events->max('business_date')?->toDateString() ?? '',
            $benefit->payments->max('payment_date')?->toDateString() ?? '',
        );
        if ($details['signed_on'] < $earliest || $details['signed_on'] > $this->timezones->todayDateString($benefit->tenant_id, $benefit->organization_unit_id)) {
            throw ValidationException::withMessages(['signed_on' => 'Use a signing date on or after the latest included assessment or payment event and no later than today.']);
        }
        if ($details['service_from'] > $benefit->termination_date->toDateString()) {
            throw ValidationException::withMessages(['service_from' => 'Enter the verified service start on or before the last day of employment.']);
        }

        $awards = array_filter(Arr::only($benefit->inputs, [
            'commuted_pension', 'retiring_gratuity', 'approved_compensation', 'unapproved_compensation',
            'other_retirement_cash', 'retirement_non_cash', 'exempt_cash',
        ]), fn (int|string|null $amount): bool => $this->math->isPositive($amount ?? '0'));
        $descriptions = $this->awardDescriptions($awards, $details);

        $resolution = $benefit->status === TerminalBenefitStatus::Resolved
            ? $benefit->events->whereIn('action', [TerminalBenefitAction::Direction, TerminalBenefitAction::Expiry])->sortByDesc('benefit_version')->first()
            : null;
        $payments = collect($this->payments->balances($benefit))->keyBy('payable');

        return [
            'employer' => ['name' => $payer->employer['legal_name'], 'tin' => $payer->employer_tin, 'address' => $payer->employer['address']],
            'employer_evidence_revision_id' => $payer->id,
            'employee_name' => $benefit->employee_name,
            'employee_number' => $benefit->employee_number,
            'assessment_reference' => $benefit->assessment_reference,
            'service_from' => $details['service_from'],
            'service_through' => $benefit->termination_date->toDateString(),
            'retention_date' => $benefit->retention_date->toDateString(),
            'direction_deadline' => $benefit->direction_deadline?->toDateString(),
            'signed_on' => $details['signed_on'],
            'awards' => $awards,
            'award_descriptions' => $descriptions,
            'scheme_approval_reference' => $benefit->inputs['scheme_approval_reference'] ?? null,
            'gross_cash' => $benefit->assessment['gross_cash'],
            'non_cash' => $benefit->assessment['non_cash_value'],
            'retained' => $benefit->assessment['retention_total'],
            'award_paid' => $payments->get(TerminalBenefitPayable::Award->value)['paid'] ?? '0.00',
            'released' => $payments->get(TerminalBenefitPayable::EmployeeRelease->value)['paid'] ?? '0.00',
            'remitted' => $payments->get(TerminalBenefitPayable::IrdRemittance->value)['paid'] ?? '0.00',
            'resolution' => $resolution === null ? null : [
                'kind' => $resolution->action->value,
                'date' => $resolution->business_date->toDateString(),
                'reference' => $resolution->reference,
                'direction_issued_on' => $resolution->directionEvidence?->issued_date?->toDateString(),
                'release_due' => $resolution->release_amount,
                'remit_due' => $resolution->remit_amount,
            ],
        ];
    }

    private function awardDescriptions(array $awards, array $details): array
    {
        $errors = [];
        $requirements = [
            'retiring_gratuity' => ['gratuity_basis' => 'Record the basis used to calculate the gratuity.', 'gratuity_uniform' => 'Confirm whether the gratuity was granted under a uniform scheme.'],
            'commuted_pension' => ['pension_uniform' => 'Confirm whether the commuted pension was granted under a uniform scheme.'],
            'other_retirement_cash' => ['other_cash_description' => 'Identify the other retirement cash award, such as an ex-gratia payment.'],
        ];
        $descriptions = [];
        foreach ($requirements as $award => $fields) {
            if (! isset($awards[$award])) {
                continue;
            }
            foreach ($fields as $field => $message) {
                if (blank($details[$field] ?? null)) {
                    $errors[$field] = $message;
                } else {
                    $descriptions[$field] = $details[$field];
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $descriptions;
    }
}
