<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Services;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;

final class PayrollTerminalBenefitAssessmentService
{
    public const SOURCE_URL = 'https://www.ird.gov.lk/en/publications/APIT_Tax_Tables/2025-2026/Table%20-%203/04.%20APIT_2526_Table_03_Text.pdf';

    private const RULE_FROM = '2025-04-01';

    private const VERIFIED_THROUGH = '2027-03-31';

    private const CURRENCY_SCALE = 2;

    private const CONCESSIONARY_THRESHOLD = '5000000';

    private const CONCESSIONARY_RATE = '0.12';

    private const STANDARD_THRESHOLD = '1800000';

    private const STANDARD_RATE = '0.36';

    private const DIRECTION_WINDOW_DAYS = 90;

    public function __construct(private readonly DecimalMath $math) {}

    /** @param array<string, string|null> $input Validated terminal benefit amounts for a single employer. */
    public function calculate(array $input): array
    {
        $terminationDate = $input['termination_date'];
        $retentionDate = $input['retention_date'];
        $this->assertSupportedDates($terminationDate, $retentionDate);

        $approvedCompensation = $input['approved_compensation'] ?? '0';
        if ($this->math->isPositive($approvedCompensation) && trim($input['scheme_approval_reference'] ?? '') === '') {
            throw ValidationException::withMessages([
                'scheme_approval_reference' => 'Enter the IRD reference for the approved compensation scheme.',
            ]);
        }

        $concessionary = $this->math->sum([
            $input['commuted_pension'] ?? '0',
            $input['retiring_gratuity'] ?? '0',
            $approvedCompensation,
        ]);
        $standardCash = $this->math->add($input['unapproved_compensation'] ?? '0', $input['other_retirement_cash'] ?? '0');
        $nonCash = $input['retirement_non_cash'] ?? '0';
        $standard = $this->math->add($standardCash, $nonCash);
        $exempt = $input['exempt_cash'] ?? '0';
        $taxableCash = $this->math->add($concessionary, $standardCash);
        $cash = $this->math->add($taxableCash, $exempt);
        if ($this->math->isZero($this->math->add($cash, $nonCash))) {
            throw ValidationException::withMessages(['benefits' => 'Enter at least one terminal benefit amount.']);
        }

        $standardTestBase = $this->math->add($input['taxable_remuneration'], $standard);
        $concessionaryExcess = $this->atLeastZero($this->math->sub($concessionary, self::CONCESSIONARY_THRESHOLD));
        $concessionaryRetention = $this->math->round(
            $this->math->mul($concessionaryExcess, self::CONCESSIONARY_RATE), self::CURRENCY_SCALE,
        );
        $standardWithholdingBase = $this->math->compare($standardTestBase, self::STANDARD_THRESHOLD) > 0 ? $standard : '0';
        $standardRetention = $this->math->round(
            $this->math->mul($standardWithholdingBase, self::STANDARD_RATE), self::CURRENCY_SCALE,
        );
        $retained = $this->math->add($concessionaryRetention, $standardRetention, self::CURRENCY_SCALE);
        $yearStart = $this->assessmentYearStart($terminationDate);
        $cashBalance = $this->math->sub($taxableCash, $retained);

        return [
            'source_url' => self::SOURCE_URL,
            'currency' => 'LKR',
            'assessment_year_start' => $yearStart->toDateString(),
            'termination_date' => $terminationDate,
            'retention_date' => $retentionDate,
            'direction_deadline' => $this->math->isPositive($retained)
                ? CarbonImmutable::parse($retentionDate, 'UTC')->addDays(self::DIRECTION_WINDOW_DAYS)->toDateString()
                : null,
            'concessionary_benefits' => $this->money($concessionary),
            'concessionary_excess' => $this->money($concessionaryExcess),
            'concessionary_retention' => $concessionaryRetention,
            'standard_benefits' => $this->money($standard),
            'standard_threshold_base' => $this->money($standardTestBase),
            'standard_retention' => $standardRetention,
            'exempt_cash' => $this->money($exempt),
            'gross_cash' => $this->money($cash),
            'non_cash_value' => $this->money($nonCash),
            'retention_total' => $retained,
            'cash_after_retention' => $this->math->add($exempt, $this->atLeastZero($cashBalance), self::CURRENCY_SCALE),
            'retention_shortfall' => $this->money($this->atLeastZero($this->math->sub('0', $cashBalance))),
        ];
    }

    private function assertSupportedDates(string $terminationDate, string $retentionDate): void
    {
        $errors = [];
        foreach (['termination_date' => $terminationDate, 'retention_date' => $retentionDate] as $key => $date) {
            if ($date < self::RULE_FROM || $date > self::VERIFIED_THROUGH) {
                $errors[$key] = 'The available Table 03 rules cover 1 April 2025 through 31 March 2027.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function assessmentYearStart(string $terminationDate): CarbonImmutable
    {
        $date = CarbonImmutable::parse($terminationDate, 'UTC');
        $aprilFirst = $date->setDate($date->year, 4, 1);

        return $date->lessThan($aprilFirst) ? $aprilFirst->subYear() : $aprilFirst;
    }

    private function atLeastZero(string $amount): string
    {
        return $this->math->isNegative($amount) ? '0' : $amount;
    }

    private function money(string $amount): string
    {
        return $this->math->normalize($amount, self::CURRENCY_SCALE);
    }
}
