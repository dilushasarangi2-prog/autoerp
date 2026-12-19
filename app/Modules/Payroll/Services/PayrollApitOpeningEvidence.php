<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\ApitEmployerYear;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollPayslipAssessmentYearWithholding;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollApitOpeningEvidence
{
    private const PAYMENTS_KEY = 'opening_review.payments';

    public function __construct(
        private readonly DecimalMath $math,
        private readonly TimezoneResolverInterface $timezones,
    ) {}

    public function snapshot(?PayrollPayslipAssessmentYearWithholding $source): ?array
    {
        if ($source?->opening_through === null
            || (! $this->math->isPositive($source->opening_taxable_pay) && ! $this->math->isPositive($source->opening_withheld))) {
            return null;
        }

        return [
            'through' => $source->opening_through->toDateString(),
            'taxable_pay' => $source->opening_taxable_pay,
            'withheld' => $source->opening_withheld,
            'source_reference' => $source->opening_reference,
        ];
    }

    public function isReviewedPriorEmployer(?array $snapshot, ?array $employment, ?int $identityRevisionId): bool
    {
        $review = $this->matchingReview($snapshot, $employment, $identityRevisionId);

        return isset($review['prior_employer_tin']) && $review['prior_employer_tin'] !== $employment['employer_tin'];
    }

    public function reviewedEmployerPayroll(?array $snapshot, ?array $employment, ?int $identityRevisionId): ?array
    {
        $review = $this->matchingReview($snapshot, $employment, $identityRevisionId);

        return $this->classifiedRegister($review, $employment['periods'] ?? []);
    }

    public function reviewedExternalRegister(?array $employment, ?int $identityRevisionId): ?array
    {
        $review = $employment['external_register'] ?? null;
        if ($identityRevisionId === null || ($review['identity_revision_id'] ?? null) !== $identityRevisionId) {
            return null;
        }

        return $this->classifiedRegister($review, $employment['periods']);
    }

    private function classifiedRegister(?array $review, array $periods): ?array
    {
        if (! isset($review['payments'])) {
            return null;
        }
        foreach ($review['payments'] as $payment) {
            if ($payment['classification'] !== PayrollApitCertificateEvidence::classificationOn($periods, $payment['payout_date'])) {
                return null;
            }
        }

        return $review;
    }

    private function matchingReview(?array $snapshot, ?array $employment, ?int $identityRevisionId): ?array
    {
        $review = $employment['opening_review'] ?? null;

        return $snapshot !== null && $review !== null && $identityRevisionId !== null
            && $review['identity_revision_id'] === $identityRevisionId && $review['snapshot'] === $snapshot ? $review : null;
    }

    public function verify(PayrollPayslip $anchor, HrEmployee $employee, string $tin, array $periods, array $input): array
    {
        $opening = $anchor->assessmentYearWithholding()->first();
        $snapshot = $this->snapshot($opening);
        $run = $anchor->payRun;
        $payout = $run->period()->sole(['payout_date'])->payout_date->toDateString();
        $start = PayrollAssessmentYearWithholdingService::startsOn($payout);
        if (! $run->employerEvidence?->confirmedFor($payout) || $snapshot === null
            || $snapshot['through'] < $start || $snapshot['through'] >= $payout) {
            throw ValidationException::withMessages(['opening_review' => 'Use a paid payslip with a verified employer and an earlier withholding balance for this assessment year.']);
        }
        if (($input['prior_employer_tin'] ?? null) === $tin) {
            throw ValidationException::withMessages(['opening_review.prior_employer_tin' => 'Enter the TIN of the different legal employer that issued the T-10.']);
        }
        $review = [
            'evidence_reference' => $input['evidence_reference'],
            'snapshot' => $snapshot,
            'identity_revision_id' => $this->identityVersion($employee, $input),
        ];

        return $review + (isset($input['payments'])
            ? ['payments' => $this->reviewPayments($input['payments'], $periods, $start, $snapshot['through'], self::PAYMENTS_KEY, $snapshot)]
            : ['prior_employer_tin' => $input['prior_employer_tin']]);
    }

    public function verifyExternalRegister(ApitEmployerYear $scope, HrEmployee $employee, array $periods, array $input): array
    {
        $today = $this->timezones->todayDateString($scope->tenant, $scope->workspace);
        $through = min($today, PayrollAssessmentYearWithholdingService::endsOn($scope->start));

        return [
            'evidence_reference' => $input['evidence_reference'],
            'identity_revision_id' => $this->identityVersion($employee, $input),
            'payments' => $this->reviewPayments($input['payments'], $periods, $scope->start, $through, 'external_register.payments'),
        ];
    }

    private function identityVersion(HrEmployee $employee, array $input): int
    {
        $identity = $employee->currentTaxIdentityReview()->first();
        if ($identity?->identity === null || $identity->row_version !== (int) $input['expected_identity_version']) {
            throw new ConflictHttpException('The employee tax identity changed. Reload this review and verify the payroll evidence.');
        }

        return $identity->id;
    }

    private function reviewPayments(array $inputs, array $periods, string $start, string $through, string $field, ?array $opening = null): array
    {
        $pay = '0';
        $withheld = '0';
        $payments = [];
        foreach ($inputs as $index => $entry) {
            $date = $entry['payout_date'];
            if ($date < $start || $date > $through) {
                throw ValidationException::withMessages([$field.'.'.$index.'.payout_date' => 'Use an eligible payout date within this assessment year.']);
            }
            if (isset($payments[$date])) {
                throw ValidationException::withMessages([$field.'.'.$index.'.payout_date' => 'Use one payroll entry per payout date.']);
            }
            $classification = PayrollApitCertificateEvidence::classificationOn($periods, $date);
            if ($classification === null) {
                throw ValidationException::withMessages([$field.'.'.$index.'.payout_date' => 'Add reviewed employment classification for this payout date.']);
            }
            $amounts = [];
            foreach (['taxable_cash', 'taxable_non_cash', 'tax_on_tax', 'excluded_benefits', 'employee_withholding'] as $amount) {
                $amounts[$amount] = $this->math->normalize($entry[$amount]);
            }
            $gross = $this->math->sum([$amounts['taxable_cash'], $amounts['taxable_non_cash'], $amounts['tax_on_tax']]);
            if (! $this->math->isPositive($this->math->add($gross, $amounts['excluded_benefits']))) {
                throw ValidationException::withMessages([$field.'.'.$index.'.taxable_cash' => 'Enter documented remuneration paid on this date.']);
            }
            $pay = $this->math->add($pay, $gross);
            $withheld = $this->math->sum([$withheld, $amounts['employee_withholding'], $amounts['tax_on_tax']]);
            $payments[$date] = ['payout_date' => $date, 'classification' => $classification, 'gross_taxable_remuneration' => $gross] + $amounts;
        }
        if ($opening !== null && ($this->math->compare($pay, $opening['taxable_pay']) !== 0 || $this->math->compare($withheld, $opening['withheld']) !== 0)) {
            throw ValidationException::withMessages([$field => 'The payout totals must match the recorded taxable pay and withholding exactly.']);
        }
        ksort($payments);

        return array_values($payments);
    }
}
