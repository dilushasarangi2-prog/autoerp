<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Modules\Hr\Http\Requests\EmployeeTaxIdentityRequest;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmployeeTaxIdentityRevision;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Hr\Services\EmployeeTaxIdentityService;

final class EmployeeTaxIdentityController
{
    public function __construct(
        private readonly EmployeeQueryService $employees,
        private readonly EmployeeTaxIdentityService $identities,
    ) {}

    public function show(EmployeeTaxIdentityRequest $request, int $employee): JsonResponse
    {
        $current = $this->identities->current($this->employee($request, $employee));

        return $this->respond($current);
    }

    public function history(EmployeeTaxIdentityRequest $request, int $employee): JsonResponse
    {
        $page = $this->employee($request, $employee)->taxIdentityRevisions()->with('reviewer:id,first_name,last_name')
            ->orderByDesc('row_version')->paginate($request->perPage())->through(fn (HrEmployeeTaxIdentityRevision $entry): array => $this->summary($entry) + [
                'evidence_reference' => $entry->identity['evidence_reference'] ?? null,
                'tin_not_required_reference' => $entry->identity['tin_not_required_reference'] ?? null,
                'withdrawal_reason' => $entry->withdrawal_reason,
            ]);

        return response()->json($page)->header('Cache-Control', 'private, no-store');
    }

    public function update(EmployeeTaxIdentityRequest $request, int $employee): JsonResponse
    {
        $identity = Arr::only($request->validated(), ['legal_name', 'identity_type', 'identity_number', 'evidence_reference']);
        $identity['tin'] = $request->validated('tin');
        if ($identity['tin'] === null) {
            $identity['tin_not_required_year'] = (int) $request->validated('tin_not_required_year');
            $identity['tin_not_required_reference'] = $request->validated('tin_not_required_reference');
        }

        return $this->respond($this->identities->record(
            $request->tenantId(), $this->workspace($request), $employee, (int) $request->currentUserId(),
            (int) $request->validated('expected_version'),
            $identity,
        ));
    }

    public function withdraw(EmployeeTaxIdentityRequest $request, int $employee): JsonResponse
    {
        return $this->respond($this->identities->record(
            $request->tenantId(), $this->workspace($request), $employee, (int) $request->currentUserId(),
            (int) $request->validated('expected_version'), null, $request->validated('reason'),
        ));
    }

    private function respond(?HrEmployeeTaxIdentityRevision $revision): JsonResponse
    {
        return response()->json(['data' => $revision === null ? null : $this->summary($revision->loadMissing('reviewer:id,first_name,last_name'))])
            ->header('Cache-Control', 'private, no-store');
    }

    private function summary(HrEmployeeTaxIdentityRevision $revision): array
    {
        $identity = $revision->identity;

        return [
            'row_version' => $revision->row_version,
            'status' => $identity === null ? 'withdrawn' : 'reviewed',
            'tin_last_four' => isset($identity['tin']) ? substr($identity['tin'], -4) : null,
            'tin_not_required_year' => $identity['tin_not_required_year'] ?? null,
            'identity_type' => $identity['identity_type'] ?? null,
            'identity_last_four' => strlen($identity['identity_number'] ?? '') > 4 ? substr($identity['identity_number'], -4) : null,
            'reviewer' => $revision->reviewer?->only(['first_name', 'last_name']),
            'recorded_at' => $revision->created_at->toISOString(),
        ];
    }

    private function employee(EmployeeTaxIdentityRequest $request, int $employee): HrEmployee
    {
        return $this->employees->employee($employee, $request->tenantId(), $this->workspace($request));
    }

    private function workspace(EmployeeTaxIdentityRequest $request): int
    {
        return $request->organizationUnitId() ?? abort(403, 'Select an HR workspace.');
    }
}
