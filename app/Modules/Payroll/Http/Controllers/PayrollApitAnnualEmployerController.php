<?php

declare(strict_types=1);

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Services\PayrollApitAnnualEmployer;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollApitAnnualEmployerController
{
    public function __construct(private readonly PayrollApitAnnualEmployer $employers) {}

    public function index(PayrollRequest $request): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $rows = $this->employers->workspace($request->tenantId(), $this->workspace($request))
            ->whereDoesntHave('replacement')->with('reviewer:id,first_name,last_name')
            ->orderByDesc('assessment_start')->orderByDesc('id')
            ->paginate($request->perPage())->through($this->employers->display(...));

        return $this->privateJson($rows->toArray());
    }

    public function confirm(PayrollRequest $request, ?int $id = null): JsonResponse
    {
        $input = $request->validate([
            'year' => [$id === null ? 'required' : 'prohibited', 'integer', 'between:1000,9998'],
            'tin' => [$id === null ? 'required' : 'prohibited', 'string', 'regex:/\A[0-9]{9}\z/'],
            'expected_version' => ['required', 'integer', $id === null ? 'in:0' : 'min:1'],
            'legal_name' => ['required', 'string', 'max:255'],
            'evidence_reference' => ['required', 'string', 'max:150'],
            'reviewed' => ['required', 'accepted'],
            'certificate_evidence' => ['nullable', 'array:address,authority_reference,reviewed', 'required_array_keys:address,authority_reference,reviewed'],
            'certificate_evidence.address' => ['required_with:certificate_evidence', 'string', 'max:750'],
            'certificate_evidence.authority_reference' => ['required_with:certificate_evidence', 'string', 'max:150'],
            'certificate_evidence.reviewed' => ['sometimes', 'accepted'],
        ]);
        $tenant = $request->tenantId();
        $workspace = $this->workspace($request);
        $data = DB::transaction(function () use ($tenant, $workspace, $input, $request, $id): array {
            $prior = $id === null ? null : $this->employers->workspace($tenant, $workspace)->findOrFail($id);
            if ($prior !== null && $prior->row_version !== (int) $input['expected_version']) {
                throw new ConflictHttpException('The annual employer evidence changed. Refresh the employer list before saving.');
            }
            $year = $prior?->assessment_start->year ?? (int) $input['year'];
            $employer = Arr::only($input, ['legal_name', 'evidence_reference']) + ['tin' => $prior?->employer['tin'] ?? $input['tin']];
            $certificate = array_key_exists('certificate_evidence', $input) ? $input['certificate_evidence'] : ($prior?->employer['certificate_evidence'] ?? null);
            if ($certificate !== null) {
                $employer['certificate_evidence'] = Arr::only($certificate, ['address', 'authority_reference']);
            }
            $review = $this->employers->confirm($tenant, $workspace, $year, (int) $request->currentUserId(), (int) $input['expected_version'], $employer);

            return $this->employers->display($review->load('reviewer:id,first_name,last_name'));
        }, attempts: 3);

        return $this->privateJson(['data' => $data], $id === null ? 201 : 200);
    }

    public function history(PayrollRequest $request, int $id): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $workspace = $this->employers->workspace($request->tenantId(), $this->workspace($request));
        $review = (clone $workspace)->findOrFail($id);
        $rows = $workspace->where('assessment_start', $review->assessment_start->toDateString())->where('employer_key', $review->employer_key)
            ->with('reviewer:id,first_name,last_name')->orderByDesc('row_version')
            ->paginate($request->perPage())->through($this->employers->display(...));

        return $this->privateJson($rows->toArray());
    }

    public function withdraw(PayrollRequest $request, int $id): JsonResponse
    {
        $input = $request->validate(['expected_version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:250']]);
        $workspace = $this->workspace($request);
        $data = DB::transaction(function () use ($request, $workspace, $id, $input): array {
            $review = $this->employers->withdraw($request->tenantId(), $workspace, $id, (int) $request->currentUserId(),
                (int) $input['expected_version'], $input['reason']);

            return $this->employers->display($review->load('reviewer:id,first_name,last_name'));
        }, attempts: 3);

        return $this->privateJson(['data' => $data]);
    }

    private function workspace(PayrollRequest $request): int
    {
        return $request->organizationUnitId() ?? abort(403, 'Select the paying workspace.');
    }

    private function privateJson(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store');
    }
}
