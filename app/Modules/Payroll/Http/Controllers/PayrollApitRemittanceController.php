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

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Services\PayrollApitRemittanceService;

final class PayrollApitRemittanceController
{
    public function __construct(private readonly PayrollApitRemittanceService $remittances) {}

    public function employees(PayrollRequest $request, int $id): JsonResponse
    {
        $input = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $run = $this->run($request, $id);

        return response()->json(['row_version' => $run->row_version] + $this->remittances->employees(
            $run, trim($input['search'] ?? ''), $request->perPage(),
        )->toArray());
    }

    public function history(PayrollRequest $request, int $id): JsonResponse
    {
        $run = $this->runs($request)->whereIn('status', [PayRunStatus::Paid, PayRunStatus::Reversed])->findOrFail($id);

        return response()->json(['row_version' => $run->row_version] + $this->remittances->history($run, $request->perPage())->toArray());
    }

    public function candidates(PayrollRequest $request, int $id): JsonResponse
    {
        $input = $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        return response()->json($this->remittances->candidates($this->run($request, $id), trim($input['search'] ?? ''), $request->perPage()));
    }

    public function store(PayrollRequest $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'liability_line_id' => ['required', 'integer', 'min:1'],
            'funding_line_id' => ['required', 'integer', 'min:1'],
            'reference' => ['required', 'string', 'max:120'],
            'allocations' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'allocations.*' => ['required', 'array:payslip_id,amount'],
            'allocations.*.payslip_id' => ['required', 'integer', 'min:1', 'distinct'],
            'allocations.*.amount' => ['required', 'string', 'regex:/^\d{1,14}(?:\.\d{1,6})?$/D', 'numeric', 'gt:0'],
        ]);
        $version = $this->remittances->match($request->tenantId(), $this->workspace($request), $id, $request->currentUserId(), $data);

        return response()->json(['row_version' => $version], 201);
    }

    public function remove(PayrollRequest $request, int $id, int $remittance): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $version = $this->remittances->remove($request->tenantId(), $this->workspace($request), $id, $remittance, $request->currentUserId(), $data);

        return response()->json(['row_version' => $version]);
    }

    private function run(PayrollRequest $request, int $id): PayrollPayRun
    {
        return $this->runs($request)->where('status', PayRunStatus::Paid)->findOrFail($id);
    }

    private function runs(PayrollRequest $request): Builder
    {
        return PayrollPayRun::query()->ownedByWorkspace($request->tenantId(), $this->workspace($request));
    }

    private function workspace(PayrollRequest $request): int
    {
        return $request->organizationUnitId() ?? abort(403, 'Select the paying workspace.');
    }
}
