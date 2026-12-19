<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Enums\PayrollWithholdingBasis;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollEmployeeWithholdingAssignment;
use Modules\Payroll\Models\PayrollTaxTable;
use Modules\Payroll\Services\PayrollAssessmentYearWithholdingService;
use Modules\Tenant\Models\TenantModel;

final class PayrollWithholdingAssignmentController
{
    public function __construct(private readonly PayrollAssessmentYearWithholdingService $assessmentYear) {}

    public function index(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate(['employee_id' => ['sometimes', 'integer', 'min:1']]);

        return response()->json($this->workspaceAssignments($request)
            ->when(isset($validated['employee_id']), fn (Builder $assignments) => $assignments->where('employee_id', $validated['employee_id']))
            ->with($this->displayRelations())->orderByDesc('effective_from')->orderByDesc('id')
            ->paginate($request->perPage())->through($this->display(...)));
    }

    public function store(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate(['employee_id' => ['required', 'integer', 'min:1'], ...$this->rules('required')]);
        $opening = $validated['opening'] ?? null;
        unset($validated['opening']);
        $assignment = DB::transaction(function () use ($request, $validated, $opening): PayrollEmployeeWithholdingAssignment {
            TenantModel::query()->whereKey($request->tenantId())->lockForUpdate()->firstOrFail(['id']);
            $workspace = $this->workspaceId($request);
            $employee = HrEmployee::query()->where('organization_unit_id', $workspace)
                ->whereKey($validated['employee_id'])->lockForUpdate()->first(['id']);
            if ($employee === null) {
                throw ValidationException::withMessages(['employee_id' => 'Select an employee from this workspace.']);
            }
            $assignment = new PayrollEmployeeWithholdingAssignment($validated + [
                'tenant_id' => $request->tenantId(),
                'organization_unit_id' => $workspace,
            ]);
            $this->validateSchedule($request, $assignment, $opening['covered_through'] ?? null);
            $assignment->save();
            $this->saveOpening($assignment, $opening);

            return $assignment->refresh()->load($this->displayRelations());
        }, attempts: 3);

        return response()->json(['data' => $this->display($assignment)], 201);
    }

    public function update(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate(['expected_version' => ['required', 'integer', 'min:1'], ...$this->rules('sometimes')]);
        $expectedVersion = (int) $validated['expected_version'];
        $changeOpening = array_key_exists('opening', $validated);
        $opening = $validated['opening'] ?? null;
        unset($validated['expected_version'], $validated['opening']);

        $assignment = DB::transaction(function () use ($request, $id, $expectedVersion, $validated, $changeOpening, $opening): ?PayrollEmployeeWithholdingAssignment {
            TenantModel::query()->whereKey($request->tenantId())->lockForUpdate()->firstOrFail(['id']);
            $assignment = $this->workspaceAssignments($request)->with('opening')->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($assignment->row_version !== $expectedVersion) {
                return null;
            }
            $assignment->fill($validated);
            $openingThrough = $changeOpening ? ($opening['covered_through'] ?? null) : $assignment->opening?->covered_through->toDateString();
            $this->validateSchedule($request, $assignment, $openingThrough);
            $assignment->row_version++;
            $assignment->save();
            if ($changeOpening) {
                $this->saveOpening($assignment, $opening);
            }

            return $assignment->load($this->displayRelations());
        }, attempts: 3);

        if ($assignment === null) {
            return response()->json(['message' => 'Withholding assignment was changed by someone else. Reload before saving.'], 409);
        }

        return response()->json(['data' => $this->display($assignment)]);
    }

    private function display(PayrollEmployeeWithholdingAssignment $assignment): PayrollEmployeeWithholdingAssignment
    {
        $table = $assignment->taxTable;
        if ($table !== null) {
            $table->setAttribute('withholding_basis', $table->withholdingBasis()->value)
                ->setAttribute('effective_from', $table->startsOn())
                ->unsetRelation('effectiveDate')->unsetRelation('calculationPolicy');
        }

        return $assignment;
    }

    /** @return Builder<PayrollEmployeeWithholdingAssignment> */
    private function workspaceAssignments(PayrollRequest $request): Builder
    {
        return PayrollEmployeeWithholdingAssignment::query()->forTenant($request->tenantId())
            ->where('organization_unit_id', $this->workspaceId($request));
    }

    private function workspaceId(PayrollRequest $request): int
    {
        return $request->organizationUnitId()
            ?? throw ValidationException::withMessages(['organization_unit_id' => 'Select the paying workspace.']);
    }

    private function displayRelations(): array
    {
        return [
            'employee' => fn ($employees) => $employees->withTrashed()->select(explode(',', HrEmployee::DISPLAY_COLUMNS)),
            'taxTable:id,name,code,is_active,effective_year',
            'taxTable.effectiveDate', 'taxTable.calculationPolicy',
            'opening:assignment_id,covered_through,taxable_pay,withheld,reference',
        ];
    }

    private function rules(string $presence): array
    {
        return [
            'tax_table_id' => [$presence, 'integer', 'min:1'],
            'effective_from' => [$presence, 'date_format:Y-m-d', 'regex:/^[1-9][0-9]{3}-/'],
            'effective_through' => ['nullable', 'date_format:Y-m-d', 'regex:/^[1-9][0-9]{3}-/'],
            'assessment_reference' => [$presence, 'required', 'string', 'max:120'],
            'opening' => ['sometimes', 'nullable', 'array:covered_through,taxable_pay,withheld,reference', 'required_array_keys:covered_through,taxable_pay,withheld,reference'],
            'opening.covered_through' => ['required_with:opening', 'date_format:Y-m-d', 'regex:/^[1-9][0-9]{3}-/'],
            'opening.taxable_pay' => ['required_with:opening', 'numeric', 'decimal:0,6', 'between:0,99999999999999.999999'],
            'opening.withheld' => ['required_with:opening', 'numeric', 'decimal:0,6', 'between:0,99999999999999.999999'],
            'opening.reference' => ['required_with:opening', 'string', 'max:120'],
        ];
    }

    private function validateSchedule(PayrollRequest $request, PayrollEmployeeWithholdingAssignment $assignment, ?string $openingThrough): void
    {
        $start = $assignment->effective_from->toDateString();
        $end = $assignment->effective_through?->toDateString();
        $table = PayrollTaxTable::query()->forTenant($request->tenantId(), $request->organizationUnitId())
            ->with(['effectiveDate', 'calculationPolicy'])->find($assignment->tax_table_id);
        if ($table === null || ($assignment->isDirty(['tax_table_id', 'effective_from']) && (! $table->is_active || $table->startsOn() > $start))) {
            throw ValidationException::withMessages(['tax_table_id' => 'Select an active tax table available in this workspace on the assignment start date.']);
        }
        if ($table->withholdingBasis() === PayrollWithholdingBasis::EmployerLumpSum) {
            throw ValidationException::withMessages(['tax_table_id' => 'Select this table when creating an off-cycle run. Choose a regular-pay table for the employee assignment.']);
        }
        if ($table->withholdingBasis() === PayrollWithholdingBasis::AssessmentYear) {
            $yearStart = $table->startsOn();
            if (PayrollAssessmentYearWithholdingService::startsOn($start) !== $yearStart) {
                throw ValidationException::withMessages(['effective_from' => 'Select a date within the tax table’s assessment year.']);
            }
            $lastDay = PayrollAssessmentYearWithholdingService::endsOn($yearStart);
            if ($end !== null && $end !== $lastDay) {
                throw ValidationException::withMessages(['effective_through' => 'The assignment ends on March 31 for this assessment year.']);
            }
            $assignment->effective_through = $end = $lastDay;
            if ($openingThrough !== null && ($openingThrough < $yearStart || $openingThrough >= $start)) {
                throw ValidationException::withMessages(['opening.covered_through' => 'The opening balance must end within this assessment year and before the assignment starts.']);
            }
            if ($openingThrough !== null) {
                $this->assessmentYear->assertOpeningDoesNotOverlapPaidPayroll($request->tenantId(), $assignment->employee_id, $table, $openingThrough);
            }
        } elseif ($openingThrough !== null) {
            throw ValidationException::withMessages(['opening.covered_through' => 'Opening balances apply to assessment-year schedules.']);
        }
        if ($end !== null && $end < $start) {
            throw ValidationException::withMessages(['effective_through' => 'The end date must be on or after the start date.']);
        }

        $overlap = $this->workspaceAssignments($request)->where('employee_id', $assignment->employee_id)
            ->when($assignment->exists, fn (Builder $assignments) => $assignments->whereKeyNot($assignment->id))
            ->when($end !== null, fn (Builder $assignments) => $assignments->where('effective_from', '<=', $end))
            ->where(fn (Builder $dates) => $dates->whereNull('effective_through')->orWhere('effective_through', '>=', $start))
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['effective_from' => 'These dates overlap a withholding assignment for this employee.']);
        }
    }

    private function saveOpening(PayrollEmployeeWithholdingAssignment $assignment, ?array $opening): void
    {
        if ($opening === null) {
            $assignment->opening()->first()?->delete();

            return;
        }

        $assignment->opening()->updateOrCreate(['tenant_id' => $assignment->tenant_id], $opening);
    }
}
