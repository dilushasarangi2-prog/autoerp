<?php

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\OrganizationUnitUserAccessCheckerInterface;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Services\PayrollApitAnnualEmployer;
use Modules\Payroll\Services\PayrollApitPaymentReviews;
use Modules\Payroll\Services\PayrollApitStatement;
use Modules\Payroll\Services\PayrollAssessmentYearWithholdingService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollApitPaymentReviewController
{
    private const AMOUNT = ['required', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,2})?\z/'];

    public function __construct(
        private readonly PayrollApitAnnualEmployer $employers,
        private readonly PayrollApitStatement $statement,
        private readonly PayrollApitPaymentReviews $payments,
        private readonly OrganizationUnitUserAccessCheckerInterface $workspaceAccess,
    ) {}

    public function history(PayrollRequest $request, int $id): JsonResponse
    {
        $input = $request->validate(['month' => ['required', 'date_format:Y-m'], 'page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        [$workspace, $workspaces] = $this->access($request);
        $scope = $this->employers->active($request->tenantId(), $workspace, $id)->employerYear();
        $this->requireMonth($scope->start, $input['month']);
        $rows = $this->payments->year($scope)->where('payment_month', $input['month'].'-01')
            ->whereHas('employerRevision', fn ($employers) => $employers->whereIn('organization_unit_id', $workspaces))
            ->with('reviewer:id,first_name,last_name')->orderByDesc('row_version')->paginate($request->perPage())->through($this->payments->display(...));

        return $this->privateJson($rows->toArray());
    }

    public function record(PayrollRequest $request, int $id): JsonResponse
    {
        $input = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'expected_version' => ['required', 'integer', 'min:0'],
            'expected_regular_matched' => self::AMOUNT,
            'expected_terminal_matched' => self::AMOUNT,
            'regular_paid' => self::AMOUNT,
            'terminal_paid' => self::AMOUNT,
            'reference' => ['required', 'string', 'max:200'],
            'difference_reason' => ['nullable', 'string', 'max:350'],
            'reviewed' => ['required', 'accepted'],
        ]);

        return $this->write($request, $id, $input, false);
    }

    public function withdraw(PayrollRequest $request, int $id): JsonResponse
    {
        $input = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:350'],
        ]);

        return $this->write($request, $id, $input, true);
    }

    private function write(PayrollRequest $request, int $id, array $input, bool $withdraw): JsonResponse
    {
        [$workspace, $workspaces] = $this->access($request);
        $actor = (int) $request->currentUserId();
        try {
            $review = DB::transaction(function () use ($request, $id, $input, $withdraw, $workspace, $workspaces, $actor) {
                $employer = $this->employers->active($request->tenantId(), $workspace, $id, lock: true);
                $scope = $employer->employerYear();
                $this->requireMonth($scope->start, $input['month']);
                if ($withdraw) {
                    return $this->payments->withdraw($employer, $workspaces, $actor, $input);
                }

                $comparison = $this->statement->paymentComparison($scope, $workspaces, $input['month']);

                return $this->payments->record($employer, $workspaces, $actor, $input, $comparison);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw new ConflictHttpException('This payment review changed. Refresh the statement totals before saving.', $exception);
        }

        return $this->privateJson(['data' => $this->payments->display($review->load('reviewer:id,first_name,last_name'))], 201);
    }

    private function requireMonth(string $start, string $month): void
    {
        $date = $month.'-01';
        if ($date < $start || $date > PayrollAssessmentYearWithholdingService::endsOn($start)) {
            throw ValidationException::withMessages(['month' => 'Choose a month in this employer’s assessment year.']);
        }
    }

    private function access(PayrollRequest $request): array
    {
        $workspace = $request->organizationUnitId() ?? abort(403, 'Select the paying workspace.');
        $workspaces = $this->workspaceAccess->accessibleOrganizationUnitIds((int) $request->currentUserId(), $request->tenantId());
        abort_unless(in_array($workspace, $workspaces, true), 403, 'Select a paying workspace you can access.');

        return [$workspace, $workspaces];
    }

    private function privateJson(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store');
    }
}
