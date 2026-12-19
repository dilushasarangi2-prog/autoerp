<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Tests;

use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\Services\PayrollTerminalBenefitAssessmentService;
use Tests\TestCase;

final class PayrollTerminalBenefitAssessmentTest extends TestCase
{
    public function test_both_thresholds_are_inclusive_and_use_separate_bases(): void
    {
        $result = $this->assess([
            'retiring_gratuity' => '5000000',
            'unapproved_compensation' => '200000',
            'taxable_remuneration' => '1600000',
            'exempt_cash' => '80000',
        ]);

        self::assertSame('0.00', $result['retention_total']);
        self::assertSame('1800000.00', $result['standard_threshold_base']);
        self::assertSame('5280000.00', $result['cash_after_retention']);
        self::assertNull($result['direction_deadline']);
    }

    public function test_noncash_benefits_use_market_value_and_expose_a_cash_shortfall(): void
    {
        $result = $this->assess([
            'retirement_non_cash' => '200000',
            'taxable_remuneration' => '1600000.01',
            'exempt_cash' => '90000',
        ]);

        self::assertSame('72000.00', $result['standard_retention']);
        self::assertSame('72000.00', $result['retention_shortfall']);
        self::assertSame('90000.00', $result['cash_after_retention']);
    }

    public function test_amount_rounding_and_deadline_use_cent_precision_and_calendar_days(): void
    {
        $result = $this->assess([
            'termination_date' => '2026-03-31',
            'retention_date' => '2026-04-01',
            'retiring_gratuity' => '5000000.13',
            'unapproved_compensation' => '0.02',
            'taxable_remuneration' => '1800000',
        ]);

        self::assertSame('2025-04-01', $result['assessment_year_start']);
        self::assertSame('0.02', $result['concessionary_retention']);
        self::assertSame('0.01', $result['standard_retention']);
        self::assertSame('0.03', $result['retention_total']);
        self::assertSame('2026-06-30', $result['direction_deadline']);
    }

    public function test_dates_outside_the_verified_period_are_rejected(): void
    {
        try {
            $this->assess(['termination_date' => '2025-03-31', 'retention_date' => '2027-04-01']);
            self::fail('Expected the unsupported assessment dates to be rejected.');
        } catch (ValidationException $exception) {
            self::assertSame(['termination_date', 'retention_date'], array_keys($exception->errors()));
        }
    }

    private function assess(array $values): array
    {
        return (new PayrollTerminalBenefitAssessmentService(new DecimalMath))->calculate($values + [
            'termination_date' => '2026-11-30',
            'retention_date' => '2026-12-15',
            'taxable_remuneration' => '0',
        ]);
    }
}
