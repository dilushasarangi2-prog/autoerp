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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\Enums\PayrollTaxablePayBasis;
use Modules\Payroll\Enums\PayrollTaxCalculationMethod;
use Modules\Payroll\Enums\PayrollWithholdingBasis;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollTaxTable;
use Modules\Payroll\Services\PayrollAssessmentYearWithholdingService;
use Modules\Tenant\Models\TenantModel;

final class PayrollTaxTableController
{
    private const DETAIL_RELATIONS = ['brackets.fixedDeduction', 'calculationPolicy', 'effectiveDate'];

    public function __construct(private readonly DecimalMath $math) {}

    public function index(PayrollRequest $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'active_only' => ['sometimes', 'boolean'],
            'for_assignment' => ['sometimes', 'boolean'],
            'withholding_basis' => ['sometimes', Rule::in([PayrollWithholdingBasis::AssessmentYear->value, PayrollWithholdingBasis::EmployerLumpSum->value])],
        ]);
        $search = trim($validated['search'] ?? '');

        $tables = PayrollTaxTable::query()
            ->with(self::DETAIL_RELATIONS)->withExists('employeeOnly')
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->when($request->boolean('active_only'), fn (Builder $tables) => $tables->where('is_active', true))
            ->when($request->boolean('for_assignment'), fn (Builder $tables) => $tables->whereDoesntHave('calculationPolicy',
                fn (Builder $policy) => $policy->where('withholding_basis', PayrollWithholdingBasis::EmployerLumpSum)))
            ->when(isset($validated['withholding_basis']), fn (Builder $tables) => $tables->whereHas('calculationPolicy', fn (Builder $policies) => $policies->whereIn('withholding_basis',
                $validated['withholding_basis'] === PayrollWithholdingBasis::AssessmentYear->value
                    ? [PayrollWithholdingBasis::AssessmentYear, PayrollWithholdingBasis::EmployerLumpSum]
                    : [PayrollWithholdingBasis::EmployerLumpSum])))
            ->when($search !== '', fn (Builder $tables) => $tables->where(fn (Builder $matches) => $matches
                ->where('code', 'like', '%'.$search.'%')->orWhere('name', 'like', '%'.$search.'%')))
            ->latestEffectiveFirst()
            ->paginate($perPage)->through(fn (PayrollTaxTable $table) => $this->withCalculationPolicy($table));

        return response()->json($tables);
    }

    public function store(PayrollRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:100'],
            'effective_year' => ['required_without:effective_from', 'integer', 'between:1,9999'],
            'effective_from' => ['nullable', 'date_format:Y-m-d', 'regex:/^[1-9][0-9]{3}-/'],
            'withholding_basis' => ['sometimes', Rule::enum(PayrollWithholdingBasis::class)],
            'taxable_pay_basis' => ['sometimes', Rule::enum(PayrollTaxablePayBasis::class)],
            'calculation_method' => ['sometimes', Rule::enum(PayrollTaxCalculationMethod::class)],
            'standard_personal_relief' => ['nullable', 'numeric', 'decimal:0,6', 'min:0'],
            'is_active' => ['boolean'],
            'employee_only' => ['sometimes', 'boolean'],
            ...$this->bracketRules('required'),
        ]);
        $method = PayrollTaxCalculationMethod::from($validated['calculation_method'] ?? PayrollTaxCalculationMethod::Marginal->value);
        $this->validateRelief($method, (string) ($validated['standard_personal_relief'] ?? '0'));
        $this->validateBracketRanges($validated['brackets'], $method);

        $table = DB::transaction(function () use ($validated, $request, $method): PayrollTaxTable {
            TenantModel::query()->whereKey($request->tenantId())->lockForUpdate()->firstOrFail(['id']);
            $code = strtoupper($validated['code']);
            if (PayrollTaxTable::query()->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => 'This tax table code is already in use. Choose a unique code.']);
            }
            [$effectiveYear, $effectiveFrom] = $this->effectiveSchedule($validated);
            $this->validateAssessmentYear($validated, $effectiveFrom, $method, (bool) ($validated['employee_only'] ?? false));
            $taxTable = PayrollTaxTable::create([
                'tenant_id' => $request->tenantId(),
                'organization_unit_id' => $request->organizationUnitId(),
                'code' => $code,
                'name' => $validated['name'],
                'effective_year' => $effectiveYear,
                'standard_personal_relief' => $validated['standard_personal_relief'] ?? 0,
                'is_active' => $validated['is_active'] ?? true,
            ]);

            $this->saveEffectiveDate($taxTable, $effectiveFrom);
            if ($validated['employee_only'] ?? false) {
                $taxTable->employeeOnly()->create(['tenant_id' => $taxTable->tenant_id]);
            } else {
                $this->ensureSingleSchedule($taxTable, $effectiveFrom);
            }
            $this->createBrackets($taxTable, $validated['brackets']);
            $this->saveCalculationPolicy($taxTable, $validated);

            return $this->withCalculationPolicy($taxTable->fresh(self::DETAIL_RELATIONS)->loadExists('employeeOnly'));
        });

        return response()->json(['data' => $table], 201);
    }

    public function show(PayrollRequest $request, int $id): JsonResponse
    {
        $taxTable = PayrollTaxTable::query()
            ->with(self::DETAIL_RELATIONS)->withExists('employeeOnly')
            ->forTenant($request->tenantId(), $request->organizationUnitId())
            ->findOrFail($id);

        return response()->json(['data' => $this->withCalculationPolicy($taxTable)]);
    }

    public function update(PayrollRequest $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'string', 'max:100'],
            'effective_year' => ['sometimes', 'integer', 'between:1,9999'],
            'effective_from' => ['nullable', 'date_format:Y-m-d', 'regex:/^[1-9][0-9]{3}-/'],
            'withholding_basis' => ['sometimes', Rule::enum(PayrollWithholdingBasis::class)],
            'taxable_pay_basis' => ['sometimes', Rule::enum(PayrollTaxablePayBasis::class)],
            'calculation_method' => ['sometimes', Rule::enum(PayrollTaxCalculationMethod::class)],
            'standard_personal_relief' => ['nullable', 'numeric', 'decimal:0,6', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'employee_only' => ['sometimes', 'boolean'],
            ...$this->bracketRules('sometimes'),
        ]);
        $expectedVersion = (int) $validated['expected_version'];

        $taxTable = DB::transaction(function () use ($id, $validated, $request, $expectedVersion): ?PayrollTaxTable {
            TenantModel::query()->whereKey($request->tenantId())->lockForUpdate()->firstOrFail(['id']);
            $taxTable = PayrollTaxTable::query()
                ->forTenant($request->tenantId(), $request->organizationUnitId())
                ->lockForUpdate()
                ->findOrFail($id);

            if ($taxTable->row_version !== $expectedVersion) {
                return null;
            }
            $employeeOnly = $taxTable->employeeOnly()->exists();
            if (isset($validated['employee_only']) && (bool) $validated['employee_only'] !== $employeeOnly) {
                throw ValidationException::withMessages(['employee_only' => 'Create a new tax table to change where it is used.']);
            }

            $taxTable->load(self::DETAIL_RELATIONS);
            $oldMethod = $taxTable->calculationMethod();
            $method = isset($validated['calculation_method']) ? PayrollTaxCalculationMethod::from($validated['calculation_method']) : $oldMethod;
            $relief = array_key_exists('standard_personal_relief', $validated)
                ? (string) ($validated['standard_personal_relief'] ?? '0') : $taxTable->standard_personal_relief;
            $this->validateRelief($method, $relief);
            if (isset($validated['brackets'])) {
                $this->validateBracketRanges($validated['brackets'], $method);
            } elseif ($oldMethod !== $method) {
                throw ValidationException::withMessages(['brackets' => 'Enter the complete bracket schedule when changing the calculation method.']);
            }

            [$effectiveYear, $effectiveFrom] = $this->effectiveSchedule($validated, $taxTable);
            $this->validateAssessmentYear($validated, $effectiveFrom, $method, $employeeOnly, $taxTable);
            $taxTable->update([
                'row_version' => ((int) $taxTable->row_version) + 1,
                'name' => $validated['name'] ?? $taxTable->name,
                'effective_year' => $effectiveYear,
                'standard_personal_relief' => $relief,
                'is_active' => $validated['is_active'] ?? $taxTable->is_active,
            ]);

            if (array_key_exists('effective_from', $validated)) {
                $this->saveEffectiveDate($taxTable, $effectiveFrom);
            }
            if (! $employeeOnly) {
                $this->ensureSingleSchedule($taxTable, $effectiveFrom);
            }
            if (isset($validated['brackets'])) {
                foreach ($taxTable->brackets as $bracket) {
                    $bracket->fixedDeduction?->delete();
                    $bracket->delete();
                }
                $this->createBrackets($taxTable, $validated['brackets']);
            }
            $this->saveCalculationPolicy($taxTable, $validated);

            return $this->withCalculationPolicy($taxTable->fresh(self::DETAIL_RELATIONS)->loadExists('employeeOnly'));
        });

        if ($taxTable === null) {
            return response()->json(['message' => 'Tax table was changed by someone else. Reload before saving.'], 409);
        }

        return response()->json(['data' => $taxTable]);
    }

    private function withCalculationPolicy(PayrollTaxTable $table): PayrollTaxTable
    {
        $table->setAttribute('calculation_method', $table->calculationMethod()->value);
        foreach ($table->brackets as $bracket) {
            $bracket->setAttribute('fixed_deduction', $bracket->fixedDeductionAmount())->unsetRelation('fixedDeduction');
        }

        return $table->setAttribute('withholding_basis', $table->withholdingBasis()->value)
            ->setAttribute('taxable_pay_basis', $table->taxablePayBasis()->value)
            ->setAttribute('effective_from', $table->startsOn())
            ->setAttribute('employee_only', (bool) $table->employee_only_exists)
            ->unsetRelation('calculationPolicy')
            ->unsetRelation('effectiveDate')
            ->makeHidden(['dated_start', 'employee_only_exists']);
    }

    /** @return array{int, ?string} */
    private function effectiveSchedule(array $validated, ?PayrollTaxTable $table = null): array
    {
        $date = array_key_exists('effective_from', $validated)
            ? $validated['effective_from']
            : $table?->effectiveDate?->effective_from->toDateString();
        if ($date === null) {
            return [(int) ($validated['effective_year'] ?? $table->effective_year), null];
        }

        $year = (int) substr($date, 0, 4);
        if (isset($validated['effective_year']) && (int) $validated['effective_year'] !== $year) {
            throw ValidationException::withMessages(['effective_year' => 'The effective year must match the start date.']);
        }

        $basis = $validated['withholding_basis'] ?? $table?->withholdingBasis()->value;
        if ($basis !== null && PayrollWithholdingBasis::from($basis)->isMonthly() && ! str_ends_with($date, '-01')) {
            throw ValidationException::withMessages(['effective_from' => 'A calendar-month tax table must start on the first day of a month.']);
        }

        return [$year, $date];
    }

    private function saveEffectiveDate(PayrollTaxTable $table, ?string $date): void
    {
        if ($date === null) {
            $table->effectiveDate?->delete();

            return;
        }

        $table->effectiveDate()->updateOrCreate(['tenant_id' => $table->tenant_id], ['effective_from' => $date]);
    }

    private function validateAssessmentYear(
        array $validated,
        ?string $effectiveFrom,
        PayrollTaxCalculationMethod $method,
        bool $employeeOnly,
        ?PayrollTaxTable $table = null,
    ): void {
        $basis = $validated['withholding_basis'] ?? $table?->withholdingBasis()->value;
        $isAnnual = in_array($basis, [PayrollWithholdingBasis::AssessmentYear->value, PayrollWithholdingBasis::EmployerLumpSum->value], true);
        $employerPaid = $basis !== null && PayrollWithholdingBasis::from($basis)->isEmployerPaid();
        if ($table !== null && ($isAnnual || $employerPaid || $table->withholdingBasis()->isEmployerPaid() || $table->withholdingBasis() === PayrollWithholdingBasis::AssessmentYear)
            && ($basis !== $table->withholdingBasis()->value || $effectiveFrom !== $table->startsOn())
            && $table->withholdingAssignments()->exists()) {
            throw ValidationException::withMessages(['withholding_basis' => 'Create a new tax table to change the basis or start date of this assigned schedule.']);
        }
        if (! $isAnnual && ! $employerPaid) {
            return;
        }

        $errors = [];
        if ($isAnnual && ($effectiveFrom === null || $effectiveFrom !== PayrollAssessmentYearWithholdingService::startsOn($effectiveFrom) || $effectiveFrom > '9998-04-01')) {
            $errors['effective_from'] = 'An assessment-year tax table starts on April 1.';
        }
        if ($basis === PayrollWithholdingBasis::EmployerCalendarMonth->value && $effectiveFrom === null) {
            $errors['effective_from'] = 'Enter the first day of the month when the employer-paid schedule starts.';
        }
        if (! $employeeOnly) {
            $errors['employee_only'] = 'Reserve this tax table for reviewed employee or off-cycle use.';
        }
        if ($method !== PayrollTaxCalculationMethod::WholeIncome) {
            $errors['calculation_method'] = 'Select Rate on full taxable pay for this schedule.';
        }
        $taxablePayBasis = $validated['taxable_pay_basis'] ?? $table?->taxablePayBasis()->value;
        if ($taxablePayBasis !== PayrollTaxablePayBasis::BeforeEmployeeContributions->value) {
            $errors['taxable_pay_basis'] = 'Use taxable pay before employee contributions for this schedule.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @param array{withholding_basis?: string, taxable_pay_basis?: string} $validated */
    private function saveCalculationPolicy(PayrollTaxTable $table, array $validated): void
    {
        if (! isset($validated['withholding_basis']) && ! isset($validated['taxable_pay_basis'])) {
            return;
        }

        $table->load('calculationPolicy');
        $table->calculationPolicy()->updateOrCreate(['tenant_id' => $table->tenant_id], [
            'withholding_basis' => $validated['withholding_basis'] ?? $table->withholdingBasis(),
            'taxable_pay_basis' => $validated['taxable_pay_basis'] ?? $table->taxablePayBasis(),
        ]);
    }

    /** @return array<string, list<string>> */
    private function bracketRules(string $presence): array
    {
        return [
            'brackets' => [$presence, 'array', 'list', 'min:1'],
            'brackets.*.bracket_order' => ['required', 'integer', 'between:1,65535', 'distinct'],
            'brackets.*.threshold_from' => ['required', 'numeric', 'decimal:0,6', 'min:0'],
            'brackets.*.threshold_to' => ['nullable', 'numeric', 'decimal:0,6', 'min:0'],
            'brackets.*.rate_percentage' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'brackets.*.fixed_deduction' => ['nullable', 'numeric', 'decimal:0,6', 'min:0', 'max:99999999999999.999999'],
        ];
    }

    private function validateRelief(PayrollTaxCalculationMethod $method, string $relief): void
    {
        if ($method === PayrollTaxCalculationMethod::WholeIncome && $this->math->compare($relief, '0') !== 0) {
            throw ValidationException::withMessages(['standard_personal_relief' => 'Set personal relief to zero when the formula includes fixed deductions.']);
        }
    }

    private function validateBracketRanges(array $brackets, PayrollTaxCalculationMethod $method): void
    {
        uasort($brackets, static fn (array $left, array $right): int => $left['bracket_order'] <=> $right['bracket_order']);
        $previousTo = '0';
        $wholeIncome = $method === PayrollTaxCalculationMethod::WholeIncome;
        foreach ($brackets as $index => $bracket) {
            $from = (string) $bracket['threshold_from'];
            $to = isset($bracket['threshold_to']) ? (string) $bracket['threshold_to'] : null;
            if ($previousTo === null || $this->math->compare($from, $previousTo, 6) < 0) {
                throw ValidationException::withMessages(["brackets.{$index}.threshold_from" => 'Tax brackets must be ordered and cannot overlap. An open-ended bracket must be last.']);
            }
            if ($to !== null && $this->math->compare($to, $from, 6) <= 0) {
                throw ValidationException::withMessages(["brackets.{$index}.threshold_to" => 'The upper threshold must be greater than the lower threshold.']);
            }
            if ($wholeIncome && $this->math->compare($from, $previousTo) !== 0) {
                throw ValidationException::withMessages(["brackets.{$index}.threshold_from" => 'Start at zero and use the previous upper threshold for each next bracket.']);
            }
            if ($wholeIncome !== isset($bracket['fixed_deduction'])) {
                $message = $wholeIncome ? 'Enter a fixed deduction for this bracket, including zero when applicable.'
                    : 'Fixed deductions require the full taxable pay calculation method.';
                throw ValidationException::withMessages(["brackets.{$index}.fixed_deduction" => $message]);
            }
            $previousTo = $to;
        }
        if ($wholeIncome && $previousTo !== null) {
            $last = array_key_last($brackets);
            throw ValidationException::withMessages(["brackets.{$last}.threshold_to" => 'Leave the final upper threshold empty to cover higher taxable pay.']);
        }
    }

    private function createBrackets(PayrollTaxTable $table, array $brackets): void
    {
        foreach ($brackets as $bracket) {
            $fixed = $bracket['fixed_deduction'] ?? null;
            unset($bracket['fixed_deduction']);
            $created = $table->brackets()->create($bracket + [
                'tenant_id' => $table->tenant_id,
                'organization_unit_id' => $table->organization_unit_id,
            ]);
            if ($fixed !== null) {
                $created->fixedDeduction()->create(['tenant_id' => $table->tenant_id, 'amount' => $fixed]);
            }
        }
    }

    private function ensureSingleSchedule(PayrollTaxTable $table, ?string $effectiveFrom): void
    {
        $startDate = $effectiveFrom ?? sprintf('%04d-01-01', $table->effective_year);
        if ($table->is_active && PayrollTaxTable::query()->forTenant($table->tenant_id)
            ->where('organization_unit_id', $table->organization_unit_id)
            ->whereDoesntHave('employeeOnly')
            ->startingOn($startDate)->where('is_active', true)->whereKeyNot($table->id)->exists()) {
            $field = $effectiveFrom === null ? 'effective_year' : 'effective_from';
            throw ValidationException::withMessages([$field => 'An active tax table already starts on this date in this workspace.']);
        }
    }
}
