<?php

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\DTOs\ApitEmployerYear;
use Modules\Payroll\Models\PayrollApitAnnualEmployerRevision;
use Modules\Payroll\Models\PayrollApitPaymentReview;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollApitPaymentReviews
{
    private const MISSING = 'missing';

    private const WITHDRAWN = 'withdrawn';

    private const VERIFIED = 'verified';

    private const STALE = 'stale';

    private const OUTSIDE_ACCESS = 'outside_access';

    public function __construct(
        private readonly DecimalMath $math,
        private readonly TimezoneResolverInterface $timezones,
    ) {}

    public function comparison(ApitEmployerYear $scope, array $workspaces, array $regular, array $terminal, ?string $selected = null): array
    {
        $today = $this->timezones->todayDateString($scope->tenant, $scope->workspace);
        $incomplete = $regular['incomplete'] || $terminal['incomplete'];
        $records = $this->year($scope)->whereDoesntHave('replacement')
            ->when($selected, fn (Builder $query) => $query->where('payment_month', $selected.'-01'))
            ->with(['employerRevision:id,organization_unit_id', 'reviewer:id,first_name,last_name'])
            ->get()->keyBy(fn (PayrollApitPaymentReview $row): string => $row->payment_month->format('Y-m'));
        $months = [];
        $start = CarbonImmutable::parse($selected === null ? $scope->start : $selected.'-01', 'UTC');
        $end = $selected === null ? $start->addYear() : $start->addMonth();
        for ($date = $start; $date < $end; $date = $date->addMonth()) {
            $month = $date->format('Y-m');
            $review = $records->get($month);
            $regularMatched = $this->math->round($regular['amounts'][$month] ?? '0', 2);
            $terminalMatched = $this->math->round($terminal['amounts'][$month] ?? '0', 2);
            $status = $this->status($review, $workspaces, $regularMatched, $terminalMatched, $incomplete);
            $accessible = $status !== self::OUTSIDE_ACCESS;
            $verified = $status === self::VERIFIED;
            $months[$month] = [
                'status' => $status,
                'row_version' => $accessible ? ($review?->row_version ?? 0) : null,
                'regular_matched' => $incomplete ? null : $regularMatched,
                'terminal_matched' => $incomplete ? null : $terminalMatched,
                'regular_verified' => $verified ? $review->regular_paid : null,
                'terminal_verified' => $verified ? $review->terminal_paid : null,
                'review' => $accessible && $review !== null ? $this->display($review) : null,
                'can_record' => $accessible && ! $incomplete && $date->endOfMonth()->toDateString() < $today,
            ];
        }

        return $months;
    }

    private function status(?PayrollApitPaymentReview $row, array $workspaces, string $regular, string $terminal, bool $incomplete): string
    {
        return match (true) {
            $row === null => self::MISSING,
            ! in_array($row->employerRevision->organization_unit_id, $workspaces, true) => self::OUTSIDE_ACCESS,
            $row->withdrawal_reason !== null => self::WITHDRAWN,
            $incomplete, $this->math->compare($regular, $row->regular_matched) !== 0,
            $this->math->compare($terminal, $row->terminal_matched) !== 0 => self::STALE,
            default => self::VERIFIED,
        };
    }

    /** @return Builder<PayrollApitPaymentReview> */
    public function year(ApitEmployerYear $scope): Builder
    {
        return PayrollApitPaymentReview::query()->forTenant($scope->tenant)
            ->where('employer_tin', $scope->tin)
            ->whereBetween('payment_month', [$scope->start, PayrollAssessmentYearWithholdingService::endsOn($scope->start)]);
    }

    public function record(PayrollApitAnnualEmployerRevision $employer, array $workspaces, int $actor, array $input, array $comparison): PayrollApitPaymentReview
    {
        abort_if($comparison['status'] === self::OUTSIDE_ACCESS, 403, 'The payment evidence belongs to a workspace outside your access.');
        if (! $comparison['can_record']) {
            throw ValidationException::withMessages(['month' => 'Review a completed month after resolving remittance coverage for the employer.']);
        }
        if ($this->math->compare($comparison['regular_matched'], $input['expected_regular_matched']) !== 0
            || $this->math->compare($comparison['terminal_matched'], $input['expected_terminal_matched']) !== 0) {
            throw new ConflictHttpException('The matched remittances changed. Refresh the statement totals before recording the review.');
        }
        if (($this->math->compare($input['regular_paid'], $comparison['regular_matched']) !== 0
            || $this->math->compare($input['terminal_paid'], $comparison['terminal_matched']) !== 0) && blank($input['difference_reason'] ?? null)) {
            throw ValidationException::withMessages(['difference_reason' => 'Explain the difference between the IRD amounts and the matched payments.']);
        }

        return $this->append($employer, $workspaces, $actor, $input, [
            'regular_paid' => $input['regular_paid'], 'terminal_paid' => $input['terminal_paid'],
            'regular_matched' => $comparison['regular_matched'], 'terminal_matched' => $comparison['terminal_matched'],
            'evidence' => ['reference' => $input['reference'], 'difference_reason' => $input['difference_reason'] ?? null],
        ]);
    }

    public function withdraw(PayrollApitAnnualEmployerRevision $employer, array $workspaces, int $actor, array $input): PayrollApitPaymentReview
    {
        return $this->append($employer, $workspaces, $actor, $input, ['withdrawal_reason' => $input['reason']]);
    }

    private function append(PayrollApitAnnualEmployerRevision $employer, array $workspaces, int $actor, array $input, array $evidence): PayrollApitPaymentReview
    {
        $month = $input['month'].'-01';
        $scope = $employer->employerYear();
        $previous = $this->year($scope)->where('payment_month', $month)->orderByDesc('row_version')
            ->with('employerRevision:id,organization_unit_id')->lockForUpdate()->first();
        abort_if($previous !== null && ! in_array($previous->employerRevision->organization_unit_id, $workspaces, true), 403,
            'Open this payment review from a workspace that can access its evidence.');
        $version = $previous?->row_version ?? 0;
        if ($version !== (int) $input['expected_version'] || (isset($evidence['withdrawal_reason']) && ($previous === null || $previous->withdrawal_reason !== null))) {
            throw new ConflictHttpException('This payment review changed. Refresh the statement totals before saving.');
        }

        return PayrollApitPaymentReview::query()->create($evidence + [
            'tenant_id' => $scope->tenant, 'employer_tin' => $scope->tin,
            'employer_revision_id' => $employer->id, 'reviewed_by' => $actor, 'payment_month' => $month,
            'row_version' => $version + 1, 'replaces_id' => $previous?->id,
        ]);
    }

    public function display(PayrollApitPaymentReview $row): array
    {
        return [
            'row_version' => $row->row_version,
            'regular_paid' => $row->regular_paid, 'terminal_paid' => $row->terminal_paid,
            'regular_matched' => $row->regular_matched, 'terminal_matched' => $row->terminal_matched,
            'reference' => $row->evidence['reference'] ?? null,
            'difference_reason' => $row->evidence['difference_reason'] ?? null,
            'withdrawal_reason' => $row->withdrawal_reason,
            'reviewed_at' => $row->created_at->toISOString(),
            'reviewer' => $row->reviewer?->only(['first_name', 'last_name']),
        ];
    }
}
