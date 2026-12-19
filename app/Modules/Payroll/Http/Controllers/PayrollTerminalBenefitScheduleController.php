<?php

declare(strict_types=1);

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Services\PayrollTerminalBenefitScheduleEvidence;

final class PayrollTerminalBenefitScheduleController
{
    public function __construct(private readonly PayrollTerminalBenefitScheduleEvidence $evidence) {}

    public function index(PayrollRequest $request, int $id): JsonResponse
    {
        $benefit = $this->benefit($request, $id)->load(['employerEvidence', 'employeeForFiling.currentTaxIdentityReview', 'scheduleEvidence']);
        $rows = $this->evidence->history($benefit)->paginate($request->perPage())->through($this->evidence->display(...));

        return response()->json($rows->toArray() + ['sources' => $this->evidence->sources($benefit)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(PayrollRequest $request, int $id): JsonResponse
    {
        $input = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'source_token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'name_with_initials' => ['required', 'string', 'max:100'],
            'pay_sheet_serial' => ['required', 'string', 'max:10'],
            'service_from' => ['required', 'date_format:Y-m-d'],
            'evidence_reference' => ['required', 'string', 'max:150'],
            'reviewed' => ['required', 'accepted'],
        ]);
        $review = $this->evidence->record($this->benefit($request, $id), (int) $request->currentUserId(), $input);

        return response()->json(['data' => $this->evidence->display($review)], 201)->header('Cache-Control', 'private, no-store');
    }

    private function benefit(PayrollRequest $request, int $id): PayrollTerminalBenefit
    {
        $workspace = $request->organizationUnitId() ?? abort(403, 'A payroll workspace is required.');

        return PayrollTerminalBenefit::query()->inWorkspace($request->tenantId(), $workspace)->findOrFail($id);
    }
}
