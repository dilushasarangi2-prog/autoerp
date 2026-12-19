<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\OrganizationUnitUserAccessCheckerInterface;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Services\PayrollApitWorksheetCsv;
use Modules\Payroll\Services\PayrollTerminalBenefitAnnualReview;
use Modules\Payroll\Services\PayrollTerminalBenefitScheduleWorksheet;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PayrollTerminalBenefitAnnualReviewController
{
    public function __construct(
        private readonly PayrollTerminalBenefitAnnualReview $review,
        private readonly OrganizationUnitUserAccessCheckerInterface $workspaceAccess,
    ) {}

    public function __invoke(PayrollRequest $request): JsonResponse
    {
        $input = $request->validate([
            'year' => ['required', 'integer', 'between:2025,2026'],
            'view' => ['required', 'in:months,assessments'],
            'employer_assessment' => ['nullable', 'integer', 'min:1'],
        ]);
        $tenant = $request->tenantId();
        $workspaces = $this->workspaceAccess->accessibleOrganizationUnitIds($request->currentUserId(), $tenant);
        $year = (int) $input['year'];

        $employerAssessment = isset($input['employer_assessment']) ? (int) $input['employer_assessment'] : null;

        return response()->json($input['view'] === 'months'
            ? DB::transaction(fn () => $this->review->months($tenant, $workspaces, $year, $employerAssessment))
            : DB::transaction(fn () => $this->review->assessments($tenant, $workspaces, $year, $request->perPage(), $employerAssessment)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(PayrollRequest $request, PayrollTerminalBenefitScheduleWorksheet $worksheet): StreamedResponse
    {
        $input = $request->validate([
            'year' => ['required', 'integer', 'between:2025,2026'],
            'employer_assessment' => ['required', 'integer', 'min:1'],
            'branches_confirmed' => ['required', 'accepted'],
        ]);
        $tenant = $request->tenantId();
        $workspaces = $this->workspaceAccess->accessibleOrganizationUnitIds($request->currentUserId(), $tenant);
        $year = (int) $input['year'];

        return PayrollApitWorksheetCsv::download(sprintf('schedule-02-%d-%d-worksheet.csv', $year, $year + 1),
            fn ($output) => DB::transaction(fn () => $worksheet->write($output, $tenant, $workspaces, $year, (int) $input['employer_assessment'])));
    }
}
