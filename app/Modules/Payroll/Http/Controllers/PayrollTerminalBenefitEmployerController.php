<?php

declare(strict_types=1);

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Payroll\Enums\TerminalBenefitStatus;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Models\PayrollTerminalBenefitEmployerRevision;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollTerminalBenefitEmployerController
{
    public function index(PayrollRequest $request, int $id): JsonResponse
    {
        $benefit = $this->benefit($request, $id);
        $rows = $benefit->employerRevisions()->with('recorder:id,first_name,last_name')->orderByDesc('row_version')
            ->paginate($request->perPage())->through($this->summary(...));

        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function store(PayrollRequest $request, int $id): JsonResponse
    {
        $values = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'legal_name' => ['required', 'string', 'max:255'],
            'tin' => ['required', 'string', 'regex:/\A[0-9]{9}\z/'],
            'address' => ['required', 'string', 'max:500'],
            'evidence_reference' => ['required', 'string', 'max:150'],
            'reviewed' => ['required', 'accepted'],
        ]);

        $revision = DB::transaction(function () use ($request, $id, $values): PayrollTerminalBenefitEmployerRevision {
            $benefit = $this->benefit($request, $id, lock: true);
            if (! in_array($benefit->status, [TerminalBenefitStatus::Posted, TerminalBenefitStatus::Resolved], true)) {
                throw new ConflictHttpException('Employer evidence can be recorded for a posted terminal benefit.');
            }
            $version = $benefit->employerRevisions()->orderByDesc('row_version')->lockForUpdate()->first(['row_version'])?->row_version ?? 0;
            if ($version !== (int) $values['expected_version']) {
                throw new ConflictHttpException('The paying employer evidence changed. Refresh before saving.');
            }

            return $benefit->employerRevisions()->create([
                'tenant_id' => $benefit->tenant_id,
                'recorded_by' => $request->currentUserId(),
                'row_version' => $version + 1,
                'employer_tin' => $values['tin'],
                'employer' => ['legal_name' => $values['legal_name'], 'address' => $values['address'], 'evidence_reference' => $values['evidence_reference']],
            ])->load('recorder:id,first_name,last_name');
        }, attempts: 3);

        return response()->json(['data' => $this->summary($revision)], 201)->header('Cache-Control', 'private, no-store');
    }

    private function benefit(PayrollRequest $request, int $id, bool $lock = false): PayrollTerminalBenefit
    {
        $workspace = $request->organizationUnitId() ?? abort(403, 'A payroll workspace is required.');

        return PayrollTerminalBenefit::query()->inWorkspace($request->tenantId(), $workspace)
            ->when($lock, static fn ($benefits) => $benefits->lockForUpdate())->findOrFail($id);
    }

    private function summary(PayrollTerminalBenefitEmployerRevision $revision): array
    {
        return $revision->employer + [
            'row_version' => $revision->row_version,
            'tin_ending' => substr($revision->employer_tin, -4),
            'recorded_at' => $revision->created_at->toISOString(),
            'recorder' => $revision->recorder?->only(['first_name', 'last_name']),
        ];
    }
}
