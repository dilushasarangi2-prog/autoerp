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
use Illuminate\Validation\Rule;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\CreateOffCyclePayRunData;
use Modules\Payroll\DTOs\PayrollLumpSumProjection;
use Modules\Payroll\Enums\PayRunType;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Services\PayRunExecutionService;

final class PayrollPayRunController
{
    public function __construct(
        private readonly PayRunExecutionService $executionService,
    ) {}

    public function index(PayrollRequest $request): JsonResponse
    {
        $tenantId = $request->tenantId();
        $query = PayrollPayRun::query()
            ->with([
                'period' => fn ($periods) => $periods->withWorkspaceClosure($request->organizationUnitId()),
                'structure', 'calculatedByUser:id,first_name,last_name', 'approvedByUser:id,first_name,last_name',
                'financeJournal:id,journal_number', 'financeJournal.reversals:id,reversal_of_id,journal_number',
                'replacementSource.original:id,pay_run_number', 'cancellation',
                'lumpSumWithholding' => fn ($assessments) => $assessments->select([
                    'payslip_id', 'tax_table_code', 'estimated_annual_pay', 'estimated_annual_tax', 'paid_regular_tax', 'projected_regular_tax', 'paid_lump_sum_tax',
                ])->withSum('sourceArrearsCredits as prior_arrears_credits', 'credit'),
                'arrearsCredit:payslip_id,worksheet_reference,arrears_amount,current_year_tax,prior_year_tax,withholding_before_credit,credit',
            ])
            ->withExists('payslips')
            ->withSum('employerPaidApitItems as total_employer_paid_apit', 'amount')
            ->withSum('nonCashBenefitItems as total_non_cash_benefits', 'amount')
            ->withSum('excludedReimbursementItems as total_excluded_reimbursements', 'amount')
            ->forTenant($tenantId, $request->organizationUnitId());

        if ($request->has('pay_period_id')) {
            $query->where('pay_period_id', (int) $request->input('pay_period_id'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));

        $page = $query->latest()->orderByDesc('id')->paginate($perPage)
            ->through(fn (PayrollPayRun $run) => $run->setAttribute(
                'posting_blocker', $this->executionService->postingBlocker($run, $run->payslips_exists),
            ));

        return response()->json($page);
    }

    public function store(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'pay_period_id' => ['required', 'integer'],
            'salary_structure_id' => ['nullable', 'integer'],
            'pay_run_type' => ['nullable', 'string', Rule::in(PayRunType::values())],
            'notes' => ['nullable', 'string'],
        ]);

        $payRun = $this->executionService->createPayRun(
            tenantId: $request->tenantId(),
            payPeriodId: $validated['pay_period_id'],
            structureId: $validated['salary_structure_id'] ?? null,
            type: $validated['pay_run_type'] ?? 'standard',
            notes: $validated['notes'] ?? null,
            userId: $request->currentUserId(),
            workspaceId: $request->organizationUnitId(),
        );

        return response()->json(['data' => $payRun->fresh(['period', 'structure'])], 201);
    }

    public function show(PayrollRequest $request, int $id): JsonResponse
    {
        $payRun = PayrollPayRun::query()
            ->with([
                'period' => fn ($periods) => $periods->withWorkspaceClosure($request->organizationUnitId()),
                'structure', 'payslips.employee:'.HrEmployee::DISPLAY_COLUMNS, 'calculatedByUser',
                'approvedByUser', 'paidByUser', 'reversedByUser', 'financeJournal', 'replacementSource.original:id,pay_run_number', 'cancellation',
            ])
            ->withSum('employerPaidApitItems as total_employer_paid_apit', 'amount')
            ->withSum('nonCashBenefitItems as total_non_cash_benefits', 'amount')
            ->withSum('excludedReimbursementItems as total_excluded_reimbursements', 'amount')
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->findOrFail($id);

        $hasPayslips = $payRun->payslips->isNotEmpty();
        $payRun->setAttribute('payslips_exists', $hasPayslips)
            ->setAttribute('posting_blocker', $this->executionService->postingBlocker($payRun, $hasPayslips));

        return response()->json(['data' => $payRun]);
    }

    public function replace(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $replacement = $this->executionService->createReplacement(
            $request->tenantId(), $id, (int) $request->currentUserId(), (int) $validated['expected_version'], $request->organizationUnitId(),
        );

        return response()->json(['data' => $replacement->fresh(['period', 'structure', 'replacementSource.original:id,pay_run_number'])], $replacement->wasRecentlyCreated ? 201 : 200);
    }

    public function storeOffCycle(PayrollRequest $request): JsonResponse
    {
        $projectionAmount = ['required_with:lump_sum', 'numeric', 'decimal:0,6', 'min:0', 'max:99999999999999'];
        $periodAmount = ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:99999999999999'];
        $validated = $request->validate([
            'pay_period_id' => ['required', 'integer', 'min:1'],
            'pay_run_type' => ['required', Rule::in([PayRunType::Supplementary->value, PayRunType::Bonus->value])],
            'adjustments' => ['required', 'array', 'min:1', 'max:50'],
            'adjustments.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'adjustments.*.expected_version' => ['required', 'integer', 'min:1'],
            'employee_contribution' => ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:99999999999999'],
            'employer_contribution' => ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:99999999999999'],
            'withholding_tax' => ['required_without:lump_sum', 'prohibits:lump_sum', 'numeric', 'decimal:0,6', 'min:0', 'max:99999999999999'],
            'lump_sum' => ['sometimes', 'array:tax_table_id,projected_regular_pay,projected_regular_tax,projected_lump_sum_pay,arrears_credit', 'required_array_keys:tax_table_id,projected_regular_pay,projected_regular_tax,projected_lump_sum_pay'],
            'lump_sum.tax_table_id' => ['required_with:lump_sum', 'integer', 'min:1'],
            'lump_sum.projected_regular_pay' => $projectionAmount,
            'lump_sum.projected_regular_tax' => $projectionAmount,
            'lump_sum.projected_lump_sum_pay' => $projectionAmount,
            'lump_sum.arrears_credit' => ['sometimes', 'array:worksheet_reference,prior_periods', 'required_array_keys:worksheet_reference,prior_periods'],
            'lump_sum.arrears_credit.worksheet_reference' => ['required_with:lump_sum.arrears_credit', 'string', 'max:200'],
            'lump_sum.arrears_credit.prior_periods' => ['required_with:lump_sum.arrears_credit', 'array', 'list', 'min:1', 'max:50'],
            'lump_sum.arrears_credit.prior_periods.*' => ['required', 'array:start_date,end_date,arrears,taxable_pay,tax_withheld,recomputed_tax'],
            'lump_sum.arrears_credit.prior_periods.*.start_date' => ['required', 'date_format:Y-m-d'],
            'lump_sum.arrears_credit.prior_periods.*.end_date' => ['required', 'date_format:Y-m-d'],
            'lump_sum.arrears_credit.prior_periods.*.arrears' => [...$periodAmount, 'gt:0'],
            'lump_sum.arrears_credit.prior_periods.*.taxable_pay' => $periodAmount,
            'lump_sum.arrears_credit.prior_periods.*.tax_withheld' => $periodAmount,
            'lump_sum.arrears_credit.prior_periods.*.recomputed_tax' => $periodAmount,
            'assessment_reference' => ['required', 'string', 'max:200'],
        ]);
        $versions = [];
        foreach ($validated['adjustments'] as $adjustment) {
            $versions[(int) $adjustment['id']] = (int) $adjustment['expected_version'];
        }
        $projection = $validated['lump_sum'] ?? null;

        $run = $this->executionService->createOffCycleRun($request->tenantId(), $request->organizationUnitId(), (int) $request->currentUserId(),
            new CreateOffCyclePayRunData(
                payPeriodId: (int) $validated['pay_period_id'],
                type: PayRunType::from($validated['pay_run_type']),
                adjustmentVersions: $versions,
                employeeContribution: (string) $validated['employee_contribution'],
                employerContribution: (string) $validated['employer_contribution'],
                withholdingTax: isset($validated['withholding_tax']) ? (string) $validated['withholding_tax'] : null,
                assessmentReference: $validated['assessment_reference'],
                lumpSum: $projection === null ? null : new PayrollLumpSumProjection(
                    (int) $projection['tax_table_id'], (string) $projection['projected_regular_pay'],
                    (string) $projection['projected_regular_tax'], (string) $projection['projected_lump_sum_pay'],
                    $projection['arrears_credit'] ?? null,
                ),
            ));

        return response()->json(['data' => $run], 201);
    }

    public function discardOffCycle(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $this->executionService->discardOffCycleDraft($request->tenantId(), $id, (int) $validated['expected_version'], $request->organizationUnitId());

        return response()->json(null, 204);
    }

    public function cancel(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);
        $run = $this->executionService->cancelPayRun(
            $request->tenantId(), $id, (int) $request->currentUserId(), (int) $validated['expected_version'],
            $validated['reason'], $request->organizationUnitId(),
        );

        return response()->json(['data' => $run]);
    }

    public function calculate(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $payRun = PayrollPayRun::query()->ownedByWorkspace($request->tenantId(), $request->organizationUnitId())->findOrFail($id);
        $userId = (int) $request->currentUserId();
        $expectedVersion = (int) $validated['expected_version'];

        $updated = $this->executionService->calculatePayRun((int) $payRun->id, $userId, $expectedVersion);

        return response()->json([
            'message' => 'Pay run calculated successfully.',
            'data' => $updated,
        ]);
    }

    public function approve(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $payRun = PayrollPayRun::query()->ownedByWorkspace($request->tenantId(), $request->organizationUnitId())->findOrFail($id);
        $userId = (int) $request->currentUserId();
        $expectedVersion = (int) $validated['expected_version'];

        $updated = $this->executionService->approvePayRun((int) $payRun->id, $userId, $expectedVersion);

        return response()->json([
            'message' => 'Pay run approved successfully.',
            'data' => $updated,
        ]);
    }

    public function pay(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $payRun = PayrollPayRun::query()->ownedByWorkspace($request->tenantId(), $request->organizationUnitId())->findOrFail($id);
        $userId = (int) $request->currentUserId();
        $expectedVersion = (int) $validated['expected_version'];

        $updated = $this->executionService->payPayRun((int) $payRun->id, $userId, $expectedVersion);

        return response()->json([
            'message' => 'Pay run finalized and posted to General Ledger.',
            'data' => $updated,
        ]);
    }

    public function reverse(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        $payRun = PayrollPayRun::query()->ownedByWorkspace($request->tenantId(), $request->organizationUnitId())->findOrFail($id);
        $userId = (int) $request->currentUserId();
        $expectedVersion = (int) $validated['expected_version'];

        $updated = $this->executionService->reversePayRun((int) $payRun->id, $userId, $validated['reason'], $expectedVersion);

        return response()->json([
            'message' => 'Pay run and linked GL journals reversed successfully.',
            'data' => $updated,
        ]);
    }
}
