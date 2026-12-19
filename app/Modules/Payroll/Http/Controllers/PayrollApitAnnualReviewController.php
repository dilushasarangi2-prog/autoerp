<?php

declare(strict_types=1);

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Core\Contracts\OrganizationUnitUserAccessCheckerInterface;
use Modules\Core\Contracts\PermissionCheckerInterface;
use Modules\Payroll\DTOs\ApitEmployerYear;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Services\PayrollApitAnnualEmployer;
use Modules\Payroll\Services\PayrollApitAnnualReview;
use Modules\Payroll\Services\PayrollApitStatement;
use Modules\Payroll\Services\PayrollApitWorksheetCsv;
use Modules\Payroll\Services\PayrollAuthorizationService;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PayrollApitAnnualReviewController
{
    public function __construct(
        private readonly PayrollApitAnnualReview $review,
        private readonly OrganizationUnitUserAccessCheckerInterface $workspaceAccess,
        private readonly PayrollApitAnnualEmployer $employers,
        private readonly PermissionCheckerInterface $permissions,
    ) {}

    public function __invoke(PayrollRequest $request, int $id): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $workspaces = $this->workspaces($request);

        $data = DB::transaction(fn (): array => $this->review->review($this->scope($request, $id, $workspaces), $workspaces, $request->page(), $request->perPage()));

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function download(PayrollRequest $request, int $id): StreamedResponse
    {
        $input = $request->validate(['schedule' => ['required', 'string', Rule::in(['01', '03'])], 'reconciled' => ['required', 'accepted']]);
        $workspaces = $this->workspaces($request);

        return DB::transaction(function () use ($request, $id, $workspaces, $input): StreamedResponse {
            $scope = $this->scope($request, $id, $workspaces);
            $year = (int) substr($scope->start, 0, 4);
            $schedule = $input['schedule'];

            return PayrollApitWorksheetCsv::download(sprintf('schedule-%s-%d-%d-worksheet.csv', $schedule, $year, $year + 1),
                fn ($output) => $this->review->writeWorksheet($scope, $workspaces, $schedule, $output));
        });
    }

    public function statement(PayrollRequest $request, int $id): JsonResponse
    {
        $workspaces = $this->workspaces($request);
        $includeTerminal = $this->canViewTerminal($request);
        $data = DB::transaction(fn (): array => $this->review->statement($this->scope($request, $id, $workspaces), $workspaces, $includeTerminal));

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function downloadStatement(PayrollRequest $request, int $id, PayrollApitStatement $statement): StreamedResponse
    {
        $request->validate(['reconciled' => ['required', 'accepted']]);
        $workspaces = $this->workspaces($request);

        return DB::transaction(function () use ($request, $id, $workspaces, $statement): StreamedResponse {
            $scope = $this->scope($request, $id, $workspaces);
            $year = (int) substr($scope->start, 0, 4);
            $includeTerminal = $this->canViewTerminal($request);
            $draft = $this->review->statement($scope, $workspaces, $includeTerminal);
            $filename = sprintf($includeTerminal ? 'apit-%d-%d-statement-reconciliation.csv' : 'regular-apit-%d-%d-reconciliation.csv', $year, $year + 1);

            return PayrollApitWorksheetCsv::download($filename,
                fn ($output) => $statement->write($output, $draft));
        });
    }

    private function canViewTerminal(PayrollRequest $request): bool
    {
        return $this->permissions->allows((int) $request->currentUserId(), $request->tenantId(), PayrollAuthorizationService::VIEW_PAYROLL);
    }

    private function workspaces(PayrollRequest $request): array
    {
        return $this->workspaceAccess->accessibleOrganizationUnitIds((int) $request->currentUserId(), $request->tenantId());
    }

    private function scope(PayrollRequest $request, int $id, array $workspaces): ApitEmployerYear
    {
        $workspace = $request->organizationUnitId() ?? abort(403, 'Select the paying workspace.');
        abort_unless(in_array($workspace, $workspaces, true), 403, 'Select a paying workspace you can access.');
        if ($request->routeIs('api.v1.payroll.apit-annual-employers.*')) {
            return $this->employers->active($request->tenantId(), $workspace, $id)->employerYear();
        }

        $anchor = PayrollPayslip::query()->forTenant($request->tenantId())
            ->where('organization_unit_id', $workspace)->where('status', PayslipStatus::Paid)->whereRelation('payRun', 'status', PayRunStatus::Paid)
            ->with('payRun.period:id,payout_date', 'payRun.employerEvidence')->findOrFail($id);

        return $this->review->paidEmployerYear($anchor);
    }
}
