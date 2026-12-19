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
use Modules\Payroll\Enums\CalculationType;
use Modules\Payroll\Enums\PayrollCycleType;
use Modules\Payroll\Enums\SalaryComponentType;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollSalaryComponent;
use Modules\Payroll\Models\PayrollSalaryStructure;
use Modules\Tenant\Models\TenantModel;

final class PayrollStructureController
{
    public function index(PayrollRequest $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));
        $baseCurrencyId = TenantModel::query()->whereKey($request->tenantId())->firstOrFail(['base_currency_id'])->base_currency_id;
        $assignmentEligible = $request->boolean('assignment_eligible');

        $structures = PayrollSalaryStructure::query()
            ->with(['items.component', 'currency:id,code'])
            ->withExists(['assignments', 'payRuns', 'payslips'])
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->when($assignmentEligible, fn ($query) => $query->where('is_active', true)->forBaseCurrency($baseCurrencyId))
            ->when($request->filled('search'), function ($query) use ($request): void {
                $search = $request->string('search')->trim()->toString();
                $query->where(fn ($records) => $records->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"));
            })
            ->when($request->has('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage)
            ->through(fn (PayrollSalaryStructure $structure) => $structure->setAttribute('currency_compatible', $structure->usesBaseCurrency($baseCurrencyId)));

        return response()->json($structures);
    }

    public function store(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:100'],
            'cycle_type' => ['required', 'string', Rule::in(PayrollCycleType::values())],
            'currency_id' => ['nullable', 'integer', 'min:1'],
            'description' => ['nullable', 'string'],
            ...$this->itemRules(),
        ]);

        $structure = DB::transaction(function () use ($validated, $request): PayrollSalaryStructure {
            $baseCurrencyId = TenantModel::query()->whereKey($request->tenantId())->sharedLock()->firstOrFail(['base_currency_id'])->base_currency_id;
            $structure = PayrollSalaryStructure::query()->make([
                'tenant_id' => $request->tenantId(),
                'organization_unit_id' => $request->organizationUnitId(),
                'code' => strtoupper($validated['code']),
                'name' => $validated['name'],
                'cycle_type' => PayrollCycleType::from($validated['cycle_type']),
                'currency_id' => $validated['currency_id'] ?? null,
                'description' => $validated['description'] ?? null,
            ]);
            $this->assertBaseCurrency($structure, $baseCurrencyId);
            $structure->save();

            $this->replaceItems($structure, $validated['items'] ?? []);

            return $structure->fresh(['items.component']);
        });

        return response()->json(['data' => $structure], 201);
    }

    public function show(PayrollRequest $request, int $id): JsonResponse
    {
        $structure = PayrollSalaryStructure::query()
            ->with(['items.component'])
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->findOrFail($id);

        return response()->json(['data' => $structure]);
    }

    public function update(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'string', 'max:100'],
            'cycle_type' => ['sometimes', 'string', Rule::in(PayrollCycleType::values())],
            'currency_id' => ['nullable', 'integer', 'min:1'],
            'description' => ['nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
            ...$this->itemRules(),
        ]);

        $expectedVersion = (int) $validated['expected_version'];

        $structure = DB::transaction(function () use ($id, $validated, $request, $expectedVersion): ?PayrollSalaryStructure {
            $baseCurrencyId = TenantModel::query()->whereKey($request->tenantId())->lockForUpdate()->firstOrFail(['base_currency_id'])->base_currency_id;
            $structure = PayrollSalaryStructure::query()
                ->forTenant($request->tenantId(), $request->organizationUnitId())
                ->lockForUpdate()
                ->findOrFail($id);

            if ($structure->row_version !== $expectedVersion) {
                return null;
            }

            if (isset($validated['cycle_type'])) {
                $validated['cycle_type'] = PayrollCycleType::from($validated['cycle_type']);
            }

            $wasCompatible = $structure->usesBaseCurrency($baseCurrencyId);
            $structure->fill([
                'row_version' => ((int) $structure->row_version) + 1,
                'name' => $validated['name'] ?? $structure->name,
                'cycle_type' => $validated['cycle_type'] ?? $structure->cycle_type,
                'currency_id' => array_key_exists('currency_id', $validated) ? $validated['currency_id'] : $structure->currency_id,
                'description' => array_key_exists('description', $validated) ? $validated['description'] : $structure->description,
                'is_active' => $validated['is_active'] ?? $structure->is_active,
            ]);
            if ($structure->isDirty('currency_id')) {
                $this->assertBaseCurrency($structure, $baseCurrencyId);
                if (! $wasCompatible && ($structure->assignments()->exists() || $structure->payRuns()->exists() || $structure->payslips()->exists())) {
                    throw ValidationException::withMessages([
                        'currency_id' => 'This structure has salary assignments or payroll history in its recorded currency. Create a base-currency structure and review each salary amount before reassigning employees.',
                    ]);
                }
            }
            $structure->save();

            if (isset($validated['items'])) {
                $this->replaceItems($structure, $validated['items']);
            }

            return $structure->fresh(['items.component']);
        });

        if ($structure === null) {
            return response()->json(['message' => 'Salary structure was changed by someone else. Reload before saving.'], 409);
        }

        return response()->json(['data' => $structure]);
    }

    public function destroy(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $deleted = DB::transaction(function () use ($request, $id, $validated): bool {
            $structure = PayrollSalaryStructure::query()->forTenant($request->tenantId(), $request->organizationUnitId())
                ->lockForUpdate()->findOrFail($id);
            if ($structure->row_version !== (int) $validated['expected_version']) {
                return false;
            }
            if ($structure->assignments()->exists() || $structure->payRuns()->exists() || $structure->payslips()->exists()) {
                throw ValidationException::withMessages(['structure' => 'This salary structure has assignments or payroll history and must be retained.']);
            }

            return (bool) $structure->delete();
        }, attempts: 3);
        if (! $deleted) {
            return response()->json(['message' => 'Salary structure was changed by someone else. Reload before deleting.'], 409);
        }

        return response()->json(['message' => 'Structure deleted successfully.']);
    }

    private function assertBaseCurrency(PayrollSalaryStructure $structure, ?int $baseCurrencyId): void
    {
        if (! $structure->usesBaseCurrency($baseCurrencyId)) {
            throw ValidationException::withMessages(['currency_id' => 'Payroll uses the tenant’s base currency. Choose that currency for the salary structure.']);
        }
    }

    /** @return array<string, list<string|\Stringable>> */
    private function itemRules(): array
    {
        return [
            'items' => ['nullable', 'array', 'list'],
            'items.*.salary_component_id' => ['required', 'integer', 'distinct'],
            'items.*.calculation_type' => ['required', Rule::in([CalculationType::Fixed->value, CalculationType::Percentage->value])],
            'items.*.amount_or_rate' => ['required', 'numeric', 'decimal:0,6', 'min:0'],
            'items.*.percentage_basis_component_id' => ['nullable', 'integer'],
            'items.*.formula_expression' => ['prohibited'],
            'items.*.sort_order' => ['nullable', 'integer', 'between:0,65535'],
        ];
    }

    private function replaceItems(PayrollSalaryStructure $structure, array $items): void
    {
        $components = PayrollSalaryComponent::query()
            ->forTenant((int) $structure->tenant_id, $structure->organization_unit_id)
            ->when($structure->organization_unit_id === null, fn ($query) => $query->whereNull('organization_unit_id'))
            ->whereIn('type', SalaryComponentType::STRUCTURE_TYPES)
            ->where('is_active', true)->whereKey(array_column($items, 'salary_component_id'))
            ->sharedLock()->pluck('id')->flip();
        uasort($items, static fn (array $left, array $right): int => ($left['sort_order'] ?? 0) <=> ($right['sort_order'] ?? 0));
        $earlierComponents = [];
        foreach ($items as $index => $item) {
            $componentId = (int) $item['salary_component_id'];
            $basis = $item['percentage_basis_component_id'] ?? null;
            if (! $components->has($componentId)) {
                throw ValidationException::withMessages(["items.{$index}.salary_component_id" => 'Select an active earning, non-cash benefit, or deduction in this workspace.']);
            }
            if ($basis !== null && ($item['calculation_type'] !== CalculationType::Percentage->value || ! isset($earlierComponents[$basis]))) {
                throw ValidationException::withMessages(["items.{$index}.percentage_basis_component_id" => 'A percentage basis must be a component earlier in this structure.']);
            }
            $earlierComponents[$componentId] = true;
        }

        $structure->items()->delete();
        foreach ($items as $item) {
            $structure->items()->create([
                ...$item,
                'tenant_id' => $structure->tenant_id,
                'organization_unit_id' => $structure->organization_unit_id,
                'sort_order' => $item['sort_order'] ?? 0,
            ]);
        }
    }
}
