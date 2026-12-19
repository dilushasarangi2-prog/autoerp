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
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\OrganizationUnitUserAccessCheckerInterface;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Payroll\DTOs\ApitEmployerYear;
use Modules\Payroll\Enums\ApitEmploymentClassification;
use Modules\Payroll\Enums\ApitSchedule03Basis;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Services\PayrollApitAnnualEmployer;
use Modules\Payroll\Services\PayrollApitAnnualReview;
use Modules\Payroll\Services\PayrollApitCertificateEvidence;
use Modules\Payroll\Services\PayrollApitCertificateReview;
use Modules\Payroll\Services\PayrollApitOpeningEvidence;
use Modules\Payroll\Services\PayrollAssessmentYearWithholdingService;
use Modules\Payroll\Services\PayrollPayRunEmployerEvidence;

final class PayrollApitCertificateReviewController
{
    public function __construct(
        private readonly PayrollApitCertificateReview $review,
        private readonly PayrollApitCertificateEvidence $evidence,
        private readonly PayrollPayRunEmployerEvidence $employers,
        private readonly OrganizationUnitUserAccessCheckerInterface $workspaceAccess,
        private readonly TimezoneResolverInterface $timezones,
        private readonly EmployeeQueryService $employees,
        private readonly PayrollApitOpeningEvidence $openingEvidence,
        private readonly PayrollApitAnnualEmployer $annualEmployers,
        private readonly PayrollApitAnnualReview $annual,
    ) {}

    public function __invoke(PayrollRequest $request, int $id): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $data = DB::transaction(function () use ($request, $id): array {
            $anchor = $this->anchor($request, $id);

            return $this->review->review($anchor, $this->reviewDate($anchor), $this->workspaceAccess->accessibleOrganizationUnitIds((int) $request->currentUserId(), $request->tenantId()),
                $request->page(), $request->perPage());
        });

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function externalReview(PayrollRequest $request, int $id, int $employeeId): JsonResponse
    {
        $data = DB::transaction(function () use ($request, $id, $employeeId): array {
            $scope = $this->annualScope($request, $id);
            $employee = $this->evidence->externalEmployee($scope, $employeeId);
            $revision = $this->evidence->latestForEmployees($scope->tenant, $scope->start, $scope->tin, [$employeeId], [$scope->workspace])[$employeeId][$scope->workspace] ?? null;
            $employment = $revision?->activeEvidence();
            $identity = $employee->currentTaxIdentityReview()->first();

            return [
                'assessment_start' => $scope->start,
                'assessment_end' => PayrollAssessmentYearWithholdingService::endsOn($scope->start),
                'reviewed_through' => $this->timezones->todayDateString($scope->tenant, $scope->workspace),
                'employer_token' => $this->evidence->employerToken($scope->tenant, $scope->workspace, $scope->tin),
                'employer_confirmed' => true,
                'employee_identity_version' => $identity?->identity === null ? null : $identity->row_version,
                'employment_classification' => null,
                'employment_evidence' => $revision === null ? null : $this->evidence->display($revision->loadMissing('reviewer:id,first_name,last_name'), $scope->tin),
                'employment_evidence_employer_changed' => $revision === null && $this->evidence->hasRecordedEvidence($scope->tenant, $scope->workspace, $scope->start, $employeeId),
                'external_register' => PayrollApitCertificateEvidence::editableExternalRegister($employment),
                'external_register_current' => $this->openingEvidence->reviewedExternalRegister($employment, $identity?->id) !== null,
            ];
        });

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function externalEmployees(PayrollRequest $request, int $id): JsonResponse
    {
        $values = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $scope = $this->annualScope($request, $id);
        $directory = $this->employees->lookupWorkspaceIdentity($scope->tenant, $scope->workspace, trim($values['search'] ?? ''), $request->perPage());

        return response()->json($directory)->header('Cache-Control', 'private, no-store');
    }

    public function recordEvidence(PayrollRequest $request, int $id, ?int $employeeId = null): JsonResponse
    {
        $money = ['required', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,6})?\z/'];
        $values = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'employer_token' => ['required', 'string', 'size:64'],
            'pay_sheet_serial' => ['required', 'string', 'max:60'],
            'reviewed' => ['required', 'accepted'],
            'periods' => ['required', 'array', 'list', 'min:1', 'max:366'],
            'periods.*' => ['required', 'array:from,through,classification,evidence_reference'],
            'periods.*.from' => ['required', 'date_format:Y-m-d'],
            'periods.*.through' => ['required', 'date_format:Y-m-d'],
            'periods.*.classification' => ['required', Rule::enum(ApitEmploymentClassification::class)],
            'periods.*.evidence_reference' => ['required', 'string', 'max:120'],
            'filing' => ['nullable', 'array:name_with_initials,designation,employment_from,employment_through,address,below_threshold_confirmed,evidence_reference,expected_identity_version,threshold_review',
                'required_array_keys:name_with_initials,designation,employment_from,employment_through,evidence_reference,expected_identity_version'],
            'filing.name_with_initials' => ['required_with:filing', 'string', 'max:100'],
            'filing.designation' => ['required_with:filing', 'string', 'max:100'],
            'filing.employment_from' => ['required_with:filing', 'date_format:Y-m-d'],
            'filing.employment_through' => ['required_with:filing', 'date_format:Y-m-d'],
            'filing.address' => ['nullable', 'string', 'max:300', 'not_regex:/[",\-]/'],
            'filing.below_threshold_confirmed' => ['sometimes', 'boolean'],
            'filing.evidence_reference' => ['required_with:filing', 'string', 'max:150'],
            'filing.expected_identity_version' => ['required_with:filing', 'integer', 'min:1'],
            'filing.threshold_review' => ['nullable', 'array:basis,employer_gross,employer_peak,payout_through,reviewed_gross,evidence_reference',
                'required_array_keys:basis,employer_gross,payout_through,reviewed_gross,evidence_reference'],
            'filing.threshold_review.basis' => ['required_with:filing.threshold_review', Rule::enum(ApitSchedule03Basis::class)],
            'filing.threshold_review.employer_gross' => ['required_with:filing.threshold_review', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,6})?\z/'],
            'filing.threshold_review.employer_peak' => ['required_if:filing.threshold_review.basis,combined_monthly', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,6})?\z/'],
            'filing.threshold_review.payout_through' => ['required_with:filing.threshold_review', 'date_format:Y-m-d'],
            'filing.threshold_review.reviewed_gross' => ['required_with:filing.threshold_review', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,6})?\z/'],
            'filing.threshold_review.evidence_reference' => ['required_with:filing.threshold_review', 'string', 'max:150'],
            'opening_review' => ['nullable', 'array:prior_employer_tin,payments,evidence_reference,expected_identity_version',
                'required_array_keys:evidence_reference,expected_identity_version'],
            'opening_review.prior_employer_tin' => [
                Rule::requiredIf(is_array($request->input('opening_review')) && ! $request->filled('opening_review.payments')),
                'prohibits:opening_review.payments', 'string', 'regex:/\A[0-9]{9}\z/',
            ],
            'opening_review.evidence_reference' => ['required_with:opening_review', 'string', 'max:150'],
            'opening_review.expected_identity_version' => ['required_with:opening_review', 'integer', 'min:1'],
            'external_register' => ['nullable', 'array:payments,evidence_reference,expected_identity_version',
                'required_array_keys:payments,evidence_reference,expected_identity_version'],
            'external_register.evidence_reference' => ['required_with:external_register', 'string', 'max:150'],
            'external_register.expected_identity_version' => ['required_with:external_register', 'integer', 'min:1'],
            'external_register_removal_reason' => [
                Rule::requiredIf($request->has('external_register') && $request->input('external_register') === null),
                'string', 'max:250',
            ],
        ] + $this->registerRules('opening_review', $money) + $this->registerRules('external_register', $money));
        $expectedVersion = (int) $values['expected_version'];
        unset($values['expected_version'], $values['reviewed']);

        if ($employeeId !== null && array_key_exists('opening_review', $values)) {
            throw ValidationException::withMessages(['opening_review' => 'Review an opening balance from the payslip that used it.']);
        }

        return $this->writeEvidence($request, $id, $expectedVersion, $values, null, $employeeId);
    }

    private function registerRules(string $source, array $money): array
    {
        $payments = $source.'.payments';

        return [
            $payments => ['sometimes', 'array', 'list', 'min:1', 'max:366'],
            $payments.'.*' => ['required', 'array:payout_date,taxable_cash,taxable_non_cash,tax_on_tax,excluded_benefits,employee_withholding'],
            $payments.'.*.payout_date' => ['required', 'date_format:Y-m-d', 'distinct:strict'],
            $payments.'.*.taxable_cash' => $money,
            $payments.'.*.taxable_non_cash' => $money,
            $payments.'.*.tax_on_tax' => $money,
            $payments.'.*.excluded_benefits' => $money,
            $payments.'.*.employee_withholding' => $money,
        ];
    }

    public function withdrawEvidence(PayrollRequest $request, int $id): JsonResponse
    {
        $values = $request->validate(['expected_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:250']]);

        return $this->writeEvidence($request, $id, (int) $values['expected_version'], null, $values['reason']);
    }

    public function evidenceHistory(PayrollRequest $request, int $id, ?int $employeeId = null): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $history = DB::transaction(function () use ($request, $id, $employeeId) {
            if ($employeeId !== null) {
                $scope = $this->annualScope($request, $id);
                $this->evidence->externalEmployee($scope, $employeeId);

                return $this->evidence->history($scope->tenant, $scope->workspace, $scope->start, $employeeId, $request->page(), $request->perPage());
            }

            $anchor = $this->anchor($request, $id);
            $this->reviewDate($anchor);

            return $this->evidence->history($anchor->tenant_id, $anchor->organization_unit_id, $this->assessmentStart($anchor),
                $anchor->employee_id, $request->page(), $request->perPage());
        });

        return response()->json($history)->header('Cache-Control', 'private, no-store');
    }

    public function confirmEmployer(PayrollRequest $request, int $id): JsonResponse
    {
        $values = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'legal_name' => ['required', 'string', 'max:255'],
            'tin' => ['required', 'string', 'regex:/\A[0-9]{9}\z/'],
            'address' => ['required', 'string', 'max:750'],
            'evidence_reference' => ['required', 'string', 'max:120'],
            'reviewed' => ['required', 'accepted'],
        ]);
        $version = (int) $values['expected_version'];
        unset($values['expected_version'], $values['reviewed']);
        $data = DB::transaction(function () use ($request, $id, $version, $values): array {
            $anchor = $this->anchor($request, $id);
            $this->reviewDate($anchor);
            $revision = $this->employers->confirm($anchor, $version, (int) $request->currentUserId(), $values);

            return $this->employers->display($revision->load('recorder:id,first_name,last_name'));
        }, attempts: 3);

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function employerHistory(PayrollRequest $request, int $id): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $history = DB::transaction(function () use ($request, $id) {
            $anchor = $this->anchor($request, $id);
            $this->reviewDate($anchor);

            return $anchor->payRun->employerRevisions()->with('recorder:id,first_name,last_name')
                ->orderByDesc('row_version')->paginate($request->perPage())->through($this->employers->display(...));
        });

        return response()->json($history)->header('Cache-Control', 'private, no-store');
    }

    private function writeEvidence(PayrollRequest $request, int $id, int $version, ?array $values, ?string $reason, ?int $employeeId = null): JsonResponse
    {
        $data = DB::transaction(function () use ($request, $id, $version, $values, $reason, $employeeId): array {
            if ($employeeId !== null && $request->routeIs('api.v1.payroll.apit-annual-employers.*')) {
                $scope = $this->annualScope($request, $id, lock: true);
                $revision = $this->evidence->recordExternal($scope, $employeeId, (int) $request->currentUserId(), $version, $values);

                return $this->evidence->display($revision->load('reviewer:id,first_name,last_name'));
            }
            $anchor = $this->anchor($request, $id);
            $this->reviewDate($anchor);
            $revision = $this->evidence->record($anchor, $this->assessmentStart($anchor), (int) $request->currentUserId(), $version, $values, $reason, $employeeId);

            return $this->evidence->display($revision->load('reviewer:id,first_name,last_name'));
        }, attempts: 3);

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    private function annualScope(PayrollRequest $request, int $id, bool $lock = false): ApitEmployerYear
    {
        if ($request->routeIs('api.v1.payroll.apit-annual-employers.*')) {
            $workspace = $request->organizationUnitId() ?? abort(403, 'Select the paying workspace.');

            return $this->annualEmployers->active($request->tenantId(), $workspace, $id, $lock)->employerYear();
        }
        $anchor = $this->anchor($request, $id);
        $this->reviewDate($anchor);

        return $this->annual->paidEmployerYear($anchor);
    }

    private function anchor(PayrollRequest $request, int $id): PayrollPayslip
    {
        $workspace = $request->organizationUnitId() ?? abort(403, 'Select the paying workspace.');

        return PayrollPayslip::query()->forTenant($request->tenantId())
            ->where('organization_unit_id', $workspace)->where('status', PayslipStatus::Paid)
            ->with(['employee:id,display_name,employee_number', 'payRun.period:id,payout_date', 'payRun.employerEvidence.recorder:id,first_name,last_name'])
            ->findOrFail($id);
    }

    private function reviewDate(PayrollPayslip $anchor): string
    {
        $today = $this->timezones->todayDateString($anchor->tenant_id, $anchor->organization_unit_id);
        abort_if($anchor->payRun->period->payout_date->toDateString() > $today, 422, 'This payroll payment is dated after today in the paying workspace.');

        return $today;
    }

    private function assessmentStart(PayrollPayslip $anchor): string
    {
        return PayrollAssessmentYearWithholdingService::startsOn($anchor->payRun->period->payout_date->toDateString());
    }
}
