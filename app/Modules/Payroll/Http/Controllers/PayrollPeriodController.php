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

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Payroll\Enums\PayrollCycleType;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Services\PayrollPeriodLifecycleService;

final class PayrollPeriodController
{
    public function index(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'open_only' => ['nullable', 'boolean']]);
        $search = trim($validated['search'] ?? '');
        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));

        $workspaceId = $request->organizationUnitId();
        $periods = PayrollPayPeriod::query()
            ->forTenant($request->tenantId(), $workspaceId)
            ->withWorkspaceClosure($workspaceId)
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->when($validated['open_only'] ?? false, fn ($query) => $query->openForWorkspace($workspaceId))
            ->orderByDesc('period_start')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($periods);
    }

    public function store(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'cycle_type' => ['required', 'string', Rule::in(PayrollCycleType::values())],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'payout_date' => ['required', 'date', 'after_or_equal:period_start'],
            'total_working_days' => ['required', 'integer', 'min:1', 'max:31'],
        ]);

        $tenantId = $request->tenantId();
        $workspaceId = $request->organizationUnitId();
        $startsOn = CarbonImmutable::parse($validated['period_start'])->toDateString();
        $endsOn = CarbonImmutable::parse($validated['period_end'])->toDateString();
        $data = [
            'tenant_id' => $tenantId,
            'organization_unit_id' => $workspaceId,
            'name' => $validated['name'],
            'cycle_type' => PayrollCycleType::from($validated['cycle_type']),
            'period_start' => $startsOn,
            'period_end' => $endsOn,
            'payout_date' => CarbonImmutable::parse($validated['payout_date'])->toDateString(),
            'total_working_days' => $validated['total_working_days'],
            'is_closed' => false,
        ];

        try {
            $period = PayrollPayPeriod::query()->create($data);
        } catch (UniqueConstraintViolationException $exception) {
            $duplicate = PayrollPayPeriod::query()->where('tenant_id', $tenantId)
                ->where('cycle_type', $data['cycle_type'])->whereDate('period_start', $startsOn)->whereDate('period_end', $endsOn)
                ->first(['id', 'organization_unit_id']);
            if ($duplicate === null) {
                throw $exception;
            }
            $message = $duplicate->organization_unit_id === null || $duplicate->organization_unit_id === $workspaceId
                ? 'A pay period already exists for this cycle and these dates. Select it from the pay period list.'
                : 'This cycle and date range already exist in the tenant payroll calendar. Ask your payroll administrator to review the calendar.';
            throw ValidationException::withMessages(['period_start' => $message]);
        }

        return response()->json(['data' => $period->refresh()], 201);
    }

    public function show(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate(['include_runs' => ['nullable', 'boolean']]);
        $workspaceId = $request->organizationUnitId();
        $tenantId = $request->tenantId();
        $period = PayrollPayPeriod::query()
            ->when($validated['include_runs'] ?? true, fn ($periods) => $periods
                ->with(['payRuns' => fn ($runs) => $runs->forTenant($tenantId, $workspaceId)]))
            ->withWorkspaceClosure($workspaceId)
            ->forTenant($tenantId, $workspaceId)
            ->findOrFail($id);

        return response()->json(['data' => $period]);
    }

    public function events(PayrollRequest $request, int $id): JsonResponse
    {
        $workspaceId = $request->organizationUnitId();
        $period = PayrollPayPeriod::query()->forTenant($request->tenantId(), $workspaceId)->findOrFail($id);
        $events = $period->events()->with('actor:id,first_name,last_name')
            ->when($workspaceId !== null, fn ($query) => $query->where(fn ($scoped) => $scoped
                ->where('organization_unit_id', $workspaceId)->orWhereNull('organization_unit_id')))
            ->latest('id')->paginate(min(50, $request->perPage()));

        return response()->json($events);
    }

    public function close(PayrollRequest $request, PayrollPeriodLifecycleService $lifecycle, int $id): JsonResponse
    {
        return $this->transition($request, $lifecycle, $id, true);
    }

    public function reopen(PayrollRequest $request, PayrollPeriodLifecycleService $lifecycle, int $id): JsonResponse
    {
        return $this->transition($request, $lifecycle, $id, false);
    }

    private function transition(PayrollRequest $request, PayrollPeriodLifecycleService $lifecycle, int $id, bool $close): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);
        $period = $lifecycle->transition(
            $request->tenantId(), $request->organizationUnitId(), $id, (int) $validated['expected_version'],
            $close, (int) $request->currentUserId(), $validated['reason'],
        );

        return response()->json(['data' => $period]);
    }
}
