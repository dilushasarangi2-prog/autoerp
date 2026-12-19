<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Contracts\TenantAccessProvisionerInterface;
use Modules\Finance\Contracts\FinancePostingInterface;
use Modules\Finance\Contracts\FinanceSourceReversalInterface;
use Modules\Finance\DTOs\PostingContext;
use Modules\Finance\DTOs\PostingResultData;
use Modules\Finance\Enums\JournalStatus;
use Modules\Finance\Enums\JournalType;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Hr\DTOs\CreateEmployeeData;
use Modules\Hr\DTOs\HrDepartmentData;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Services\EmployeeCreationService;
use Modules\Hr\Services\HrDepartmentService;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Models\PayrollSalaryStructure;
use Modules\User\Constants\UserGuard;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\CurrencyFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantAuthenticationFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class PayrollApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trustTenantScopedRequestContextFromPayload();
    }

    public function test_api_crud_endpoints_and_pay_run_workflow(): void
    {
        [$tenantId, $orgUnitId, $baseCurrencyId] = $this->scope();
        $email = 'payroll-api-'.Str::lower(Str::random(8)).'@example.test';
        $userId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => $email,
            'password' => 'secret-password',
        ]);

        DB::table('user_organization_units')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'user_id' => $userId,
            'status' => 'active',
            'is_default' => true,
            'default_marker' => 'default',
            'row_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        TenantAuthenticationFixture::provision($tenantId, $userId, $email);

        $provisioned = $this->withTenantExecutionContext(
            $tenantId,
            static fn (): array => app(TenantAccessProvisionerInterface::class)->provision($tenantId),
        );
        DB::table('user_roles')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'role_id' => $provisioned['role_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $token = (string) $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $orgUnitId,
            'identifier' => $email,
            'password' => 'secret-password',
        ])->assertOk()->json('token');

        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Tenant-Id' => (string) $tenantId,
        ];

        $terminalAssessmentPath = '/api/v1/payroll/terminal-benefits/assessment';
        $terminalBenefit = [
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'termination_date' => '2026-11-30',
            'retention_date' => '2026-12-15',
            'taxable_remuneration' => '1650000.01',
            'retiring_gratuity' => '4600000',
            'commuted_pension' => '700000',
            'approved_compensation' => '100000',
            'scheme_approval_reference' => 'CGIR-TEST-27',
            'unapproved_compensation' => '100000',
            'retirement_non_cash' => '50000',
            'exempt_cash' => '10000',
        ];
        $this->withHeaders($headers)->postJson($terminalAssessmentPath, $terminalBenefit)->assertOk()
            ->assertJsonPath('data.assessment_year_start', '2026-04-01')
            ->assertJsonPath('data.concessionary_excess', '400000.00')
            ->assertJsonPath('data.concessionary_retention', '48000.00')
            ->assertJsonPath('data.standard_threshold_base', '1800000.01')
            ->assertJsonPath('data.standard_retention', '54000.00')
            ->assertJsonPath('data.retention_total', '102000.00')
            ->assertJsonPath('data.cash_after_retention', '5408000.00')
            ->assertJsonPath('data.direction_deadline', '2027-03-15');
        $this->withHeaders($headers)->postJson($terminalAssessmentPath, array_replace($terminalBenefit, [
            'scheme_approval_reference' => '   ',
        ]))->assertUnprocessable()->assertJsonValidationErrors('scheme_approval_reference');
        $this->withHeaders($headers)->postJson($terminalAssessmentPath, array_replace($terminalBenefit, [
            'retention_date' => '2026-11-29',
            'taxable_remuneration' => '1.0001',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['retention_date', 'taxable_remuneration']);

        // Mock Finance posting
        $journal = $this->withTenantExecutionContext($tenantId, fn () => FinanceJournalEntry::forceCreate([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'journal_number' => 'JRN-API-101',
            'journal_type' => JournalType::General,
            'status' => JournalStatus::Posted,
            'journal_date' => now()->toDateString(),
            'source_module' => 'payroll',
            'source_type' => 'payroll_pay_run',
            'source_id' => 1,
            'source_key' => 'payroll_pay_run:api:1',
            'total_debit' => '100000.000000',
            'total_credit' => '100000.000000',
        ]));

        $fakeFinance = new class($journal->id) implements FinancePostingInterface, FinanceSourceReversalInterface
        {
            public bool $reversed = false;

            public function __construct(private readonly int $journalId) {}

            public function createDraftJournal(PostingContext $request): PostingResultData
            {
                return new PostingResultData($this->journalId, 'JRN-DRAFT', 'draft', '0.000000', '0.000000');
            }

            public function validatePosting(PostingContext $request): void {}

            public function post(PostingContext $request, ?int $postedBy = null): PostingResultData
            {
                return new PostingResultData($this->journalId, 'JRN-API-101', 'posted', '100000.000000', '100000.000000');
            }

            public function postJournal(int $journalId, ?int $postedBy = null): PostingResultData
            {
                return new PostingResultData($journalId, 'JRN-POSTED', 'posted', '100000.000000', '100000.000000');
            }

            public function reverseJournal(int $journalId, string $reversalDate, ?int $reversedBy = null, ?string $reason = null): PostingResultData
            {
                $this->reversed = true;

                return new PostingResultData($this->journalId, 'JRN-REV-101', 'reversed', '100000.000000', '100000.000000');
            }

            public function reverseSource(
                int $tenantId,
                ?int $organizationUnitId,
                string $sourceModule,
                string $sourceType,
                int $sourceId,
                string $reversalDate,
                ?int $reversedBy = null,
                ?string $reason = null,
            ): PostingResultData {
                $this->reversed = true;

                return new PostingResultData($this->journalId, 'JRN-REV-101', 'reversed', '100000.000000', '100000.000000');
            }
        };

        $this->app->instance(FinancePostingInterface::class, $fakeFinance);
        $this->app->instance(FinanceSourceReversalInterface::class, $fakeFinance);

        // 1. Create Component via API
        $compResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/components', [
            'tenant_id' => $tenantId,
            'code' => 'HOUSING',
            'name' => 'Housing Allowance',
            'type' => 'earning',
            'calculation_type' => 'fixed',
            'is_taxable' => true,
            'is_statutory_base' => false,
        ]);
        $compResp->assertStatus(201);
        $compId = $compResp->json('data.id');

        // 2. List Components (paginated)
        $listComp = $this->withHeaders($headers)->getJson("/api/v1/payroll/components?tenant_id={$tenantId}&per_page=10");
        $listComp->assertStatus(200);
        $this->assertNotEmpty($listComp->json('data'));
        $this->assertSame(10, $listComp->json('per_page'));

        // 2b. Update Component with optimistic concurrency check
        $compVersion = (int) ($compResp->json('data.row_version') ?? 1);
        $this->withHeaders($headers)->putJson("/api/v1/payroll/components/{$compId}", [
            'tenant_id' => $tenantId,
            'expected_version' => $compVersion + 99,
            'name' => 'Stale Update',
        ])->assertStatus(409);

        $updateCompResp = $this->withHeaders($headers)->putJson("/api/v1/payroll/components/{$compId}", [
            'tenant_id' => $tenantId,
            'expected_version' => $compVersion,
            'name' => 'Housing Allowance Updated',
        ])->assertStatus(200);
        $this->assertSame($compVersion + 1, (int) $updateCompResp->json('data.row_version'));

        // 3. Create Structure via API
        $foreignCurrency = CurrencyFixture::create();
        $this->withHeaders($headers)->postJson('/api/v1/payroll/structures', [
            'tenant_id' => $tenantId, 'code' => 'FOREIGN-COMP', 'name' => 'Foreign currency salary', 'cycle_type' => 'monthly', 'currency_id' => $foreignCurrency,
        ])->assertUnprocessable()->assertJsonValidationErrors('currency_id');
        $structResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/structures', [
            'tenant_id' => $tenantId,
            'code' => 'EXECUTIVE',
            'name' => 'Executive Grade Structure',
            'cycle_type' => 'monthly',
            'currency_id' => $baseCurrencyId,
            'items' => [
                [
                    'salary_component_id' => $compId,
                    'calculation_type' => 'fixed',
                    'amount_or_rate' => 25000,
                    'sort_order' => 1,
                ],
            ],
        ]);
        $structResp->assertStatus(201);
        $structId = $structResp->json('data.id');

        $this->withHeaders($headers)->putJson("/api/v1/payroll/structures/{$structId}", [
            'tenant_id' => $tenantId, 'expected_version' => $structResp->json('data.row_version'), 'currency_id' => $foreignCurrency,
        ])->assertUnprocessable()->assertJsonValidationErrors('currency_id');

        $this->withHeaders($headers)->putJson("/api/v1/payroll/structures/{$structId}", [
            'tenant_id' => $tenantId, 'expected_version' => $structResp->json('data.row_version'),
            'items' => [['salary_component_id' => $compId, 'calculation_type' => 'formula', 'amount_or_rate' => '1']],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.calculation_type');
        $this->withHeaders($headers)->putJson("/api/v1/payroll/structures/{$structId}", [
            'tenant_id' => $tenantId, 'expected_version' => $structResp->json('data.row_version'),
            'items' => [['salary_component_id' => $compId, 'calculation_type' => 'percentage', 'amount_or_rate' => '5', 'percentage_basis_component_id' => $compId]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.percentage_basis_component_id');

        $benefit = $this->withHeaders($headers)->postJson('/api/v1/payroll/components', [
            'tenant_id' => $tenantId, 'code' => 'VEHICLE-BENEFIT', 'name' => 'Vehicle benefit',
            'type' => 'non_cash_benefit', 'calculation_type' => 'fixed',
        ])->assertCreated()->assertJsonPath('data.is_taxable', true)->assertJsonPath('data.is_statutory_base', false)->json('data');
        $this->withHeaders($headers)->getJson("/api/v1/payroll/components?tenant_id={$tenantId}&structure_eligible=1&search=VEHICLE-BENEFIT")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $benefit['id']);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/structures', [
            'tenant_id' => $tenantId, 'code' => 'BENEFIT-STRUCTURE', 'name' => 'Non-cash benefit structure', 'cycle_type' => 'monthly',
            'items' => [['salary_component_id' => $benefit['id'], 'calculation_type' => 'fixed', 'amount_or_rate' => '10000']],
        ])->assertCreated()->assertJsonPath('data.items.0.component.type', 'non_cash_benefit');

        // 4. Create Employee & Assign Compensation
        $dept = $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Executive', $orgUnitId))
        );
        $employee = $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(EmployeeCreationService::class)->create(new CreateEmployeeData(
                tenantId: $tenantId,
                organizationUnitId: $orgUnitId,
                employeeNumber: 'EMP-API-1',
                firstName: 'Ruwan',
                displayName: 'Ruwan Silva',
                departmentId: $dept->id,
                status: EmployeeStatus::Active,
            ))
        );

        $this->withTenantExecutionContext($tenantId, fn () => app(EmployeeCreationService::class)->create(new CreateEmployeeData(
            tenantId: $tenantId, employeeNumber: 'EMP-API-SHARED', firstName: 'Shared', displayName: 'Shared Employee', status: EmployeeStatus::Active,
        )));
        $workspaceQuery = http_build_query(['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'for_salary_assignment' => 1]);
        $this->withHeaders($headers)->getJson('/api/v1/payroll/employees/lookup?'.$workspaceQuery)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.employee_number', 'EMP-API-1');

        $assignResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/assignments', [
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'salary_structure_id' => $structId,
            'base_salary' => 150000,
            'hourly_rate' => 937.5,
            'effective_from' => '2026-01-01',
        ]);
        $assignResp->assertStatus(201);

        $assignmentId = (int) $assignResp->json('data.id');
        $legacyStructure = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId, $foreignCurrency, $assignmentId): PayrollSalaryStructure {
            $legacy = PayrollSalaryStructure::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'LEGACY-FOREIGN',
                'name' => 'Legacy salary currency', 'cycle_type' => 'monthly', 'currency_id' => $foreignCurrency,
            ]);
            $assignment = PayrollEmployeeSalaryAssignment::query()->findOrFail($assignmentId);
            $assignment->replicate()->fill(['salary_structure_id' => $legacy->id, 'is_active' => false])->save();

            return $legacy->refresh();
        });
        $this->withHeaders($headers)->getJson("/api/v1/payroll/structures?tenant_id={$tenantId}&search=LEGACY-FOREIGN")
            ->assertOk()->assertJsonPath('data.0.currency_compatible', false);
        $this->withHeaders($headers)->getJson("/api/v1/payroll/structures?tenant_id={$tenantId}&search=LEGACY-FOREIGN&assignment_eligible=1")
            ->assertOk()->assertJsonPath('total', 0);
        $this->withHeaders($headers)->putJson("/api/v1/payroll/structures/{$legacyStructure->id}", [
            'tenant_id' => $tenantId, 'expected_version' => $legacyStructure->row_version, 'currency_id' => null,
        ])->assertUnprocessable()->assertJsonValidationErrors('currency_id');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/assignments', [
            'tenant_id' => $tenantId, 'employee_id' => $employee->id, 'salary_structure_id' => $legacyStructure->id,
            'base_salary' => 1000, 'effective_from' => '2027-01-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('salary_structure_id');
        $legacyAssignment = $this->withTenantExecutionContext($tenantId, fn () => $legacyStructure->assignments()->sole());
        $this->withHeaders($headers)->getJson("/api/v1/payroll/assignments/{$legacyAssignment->id}?tenant_id={$tenantId}")
            ->assertOk()->assertJsonPath('data.structure.currency_compatible', false);
        $reassignment = [
            'tenant_id' => $tenantId, 'expected_version' => $legacyAssignment->row_version, 'salary_structure_id' => $structId,
        ];
        $this->withHeaders($headers)->putJson("/api/v1/payroll/assignments/{$legacyAssignment->id}", $reassignment)
            ->assertUnprocessable()->assertJsonValidationErrors('base_salary');
        $this->withHeaders($headers)->putJson("/api/v1/payroll/assignments/{$legacyAssignment->id}", $reassignment + ['base_salary' => '1250', 'hourly_rate' => '0'])
            ->assertOk()->assertJsonPath('data.base_salary', '1250.000000');
        $this->withHeaders($headers)->getJson("/api/v1/payroll/assignments/{$assignmentId}?tenant_id={$tenantId}")
            ->assertOk()->assertJsonPath('data.employee.display_name', 'Ruwan Silva')
            ->assertJsonMissingPath('data.employee.user_id')->assertJsonMissingPath('data.employee.email');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/assignments', [
            'tenant_id' => $tenantId, 'employee_id' => $employee->id, 'salary_structure_id' => $structId,
            'base_salary' => 160000, 'effective_from' => '2026-05-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $earlierAssignment = [
            'tenant_id' => $tenantId, 'employee_id' => $employee->id, 'salary_structure_id' => $structId,
            'base_salary' => 140000, 'effective_from' => '2025-12-01', 'effective_to' => '2026-01-01',
        ];
        $this->withHeaders($headers)->postJson('/api/v1/payroll/assignments', $earlierAssignment)
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/assignments', array_replace($earlierAssignment, ['effective_to' => '2025-12-31']))
            ->assertCreated();
        $this->withHeaders($headers)->putJson("/api/v1/payroll/assignments/{$assignmentId}", [
            'tenant_id' => $tenantId, 'base_salary' => 160000,
        ])->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->withHeaders($headers)->putJson("/api/v1/payroll/assignments/{$assignmentId}", [
            'tenant_id' => $tenantId, 'expected_version' => $assignResp->json('data.row_version'), 'effective_to' => '2025-12-31',
        ])->assertUnprocessable()->assertJsonValidationErrors('effective_to');

        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', [
            'tenant_id' => $tenantId, 'code' => 'OVERLAPPING', 'name' => 'Overlapping bands', 'effective_year' => 2026,
            'brackets' => [
                ['bracket_order' => 1, 'threshold_from' => '0', 'threshold_to' => '200000', 'rate_percentage' => '10'],
                ['bracket_order' => 2, 'threshold_from' => '100000', 'rate_percentage' => '20'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('brackets.1.threshold_from');

        $validTax = [
            'tenant_id' => $tenantId, 'code' => 'MONTHLY', 'name' => 'Monthly tax bands', 'effective_year' => 2026,
            'withholding_basis' => 'calendar_month',
            'taxable_pay_basis' => 'before_employee_contributions',
            'brackets' => [['bracket_order' => 1, 'threshold_from' => '0', 'rate_percentage' => '5']],
        ];
        $taxResponse = $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $validTax)->assertCreated()
            ->assertJsonPath('data.effective_from', '2026-01-01')
            ->assertJsonPath('data.withholding_basis', 'calendar_month')
            ->assertJsonPath('data.taxable_pay_basis', 'before_employee_contributions');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', array_replace($validTax, ['code' => 'monthly', 'effective_year' => 2030]))
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', array_replace($validTax, ['code' => 'DUPLICATE_YEAR']))
            ->assertUnprocessable()->assertJsonValidationErrors('effective_year');
        $this->withHeaders($headers)->putJson('/api/v1/payroll/tax-tables/'.$taxResponse->json('data.id'), [
            'tenant_id' => $tenantId, 'expected_version' => $taxResponse->json('data.row_version'), 'brackets' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('brackets');
        $this->withHeaders($headers)->putJson('/api/v1/payroll/tax-tables/'.$taxResponse->json('data.id'), [
            'tenant_id' => $tenantId, 'expected_version' => $taxResponse->json('data.row_version'), 'name' => 'Updated monthly tax bands',
        ])->assertOk()->assertJsonPath('data.withholding_basis', 'calendar_month')
            ->assertJsonPath('data.taxable_pay_basis', 'before_employee_contributions');

        $datedTax = array_diff_key($validTax, ['effective_year' => true]);
        $datedTax['code'] = 'SEPTEMBER';
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $datedTax + ['effective_from' => '2026-09-02'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $datedTax + ['effective_from' => '2026-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $datedTax += ['effective_from' => '2026-09-01'];
        $datedResponse = $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $datedTax)->assertCreated()
            ->assertJsonPath('data.effective_from', '2026-09-01')->assertJsonPath('data.effective_year', 2026);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', array_replace($datedTax, ['code' => 'DUPLICATE_DATE']))
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $datedUrl = '/api/v1/payroll/tax-tables/'.$datedResponse->json('data.id');
        $datedUpdate = ['tenant_id' => $tenantId, 'expected_version' => $datedResponse->json('data.row_version')];
        $this->withHeaders($headers)->putJson($datedUrl, $datedUpdate + ['effective_year' => 2027])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_year');
        $this->withHeaders($headers)->putJson($datedUrl, $datedUpdate + ['name' => 'Updated September bands'])
            ->assertOk()->assertJsonPath('data.effective_from', '2026-09-01');
        $this->withHeaders($headers)->getJson("/api/v1/payroll/tax-tables?tenant_id={$tenantId}")
            ->assertOk()->assertJsonPath('data.0.effective_from', '2026-09-01')->assertJsonMissingPath('data.0.dated_start');

        $specific = $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', array_replace($validTax, [
            'code' => 'REVIEWED', 'name' => 'Reviewed employee withholding', 'employee_only' => true,
        ]))->assertCreated()->assertJsonPath('data.employee_only', true);
        $this->withHeaders($headers)->putJson('/api/v1/payroll/tax-tables/'.$specific->json('data.id'), [
            'tenant_id' => $tenantId, 'expected_version' => $specific->json('data.row_version'), 'employee_only' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('employee_only');
        $withholdingUrl = '/api/v1/payroll/withholding-assignments';
        $assessment = [
            'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id, 'tax_table_id' => $specific->json('data.id'),
            'effective_from' => '2026-06-01', 'assessment_reference' => 'ASSESSMENT-01',
        ];
        $this->withHeaders($headers)->postJson($withholdingUrl, $assessment + ['effective_through' => '2026-05-31'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_through');
        $createdAssessment = $this->withHeaders($headers)->postJson($withholdingUrl, $assessment)
            ->assertCreated()->assertJsonPath('data.tax_table.code', 'REVIEWED')->assertJsonPath('data.employee.id', $employee->id);
        $this->withHeaders($headers)->postJson($withholdingUrl, array_replace($assessment, ['effective_from' => '2026-07-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->withHeaders($headers)->getJson($withholdingUrl.'?'.http_build_query(['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id]))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.assessment_reference', 'ASSESSMENT-01');
        $assessmentUrl = $withholdingUrl.'/'.$createdAssessment->json('data.id');
        $this->withHeaders($headers)->putJson($assessmentUrl, [
            'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'expected_version' => 500, 'assessment_reference' => 'STALE',
        ])->assertConflict();
        $this->withHeaders($headers)->putJson($assessmentUrl, [
            'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'expected_version' => $createdAssessment->json('data.row_version'), 'effective_through' => '2026-06-30',
        ])->assertOk()->assertJsonPath('data.effective_through', '2026-06-30');

        $annual = [
            'tenant_id' => $tenantId, 'code' => 'ANNUAL', 'name' => 'April to March', 'effective_from' => '2026-04-01',
            'withholding_basis' => 'assessment_year', 'taxable_pay_basis' => 'before_employee_contributions',
            'employee_only' => true, 'calculation_method' => 'whole_income',
            'brackets' => [['bracket_order' => 1, 'threshold_from' => '0', 'rate_percentage' => '6', 'fixed_deduction' => '108000']],
        ];
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', array_replace($annual, ['effective_from' => '2026-04-02', 'employee_only' => false]))
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from', 'employee_only']);
        $annualTable = $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $annual)->assertCreated()
            ->assertJsonPath('data.withholding_basis', 'assessment_year');
        $annualAssignment = array_replace($assessment, ['tax_table_id' => $annualTable->json('data.id'), 'effective_from' => '2026-08-01']);
        $opening = ['covered_through' => '2026-07-31', 'taxable_pay' => '1500000', 'withheld' => '6000', 'reference' => 'T-10 review'];
        $this->withHeaders($headers)->postJson($withholdingUrl, $annualAssignment + ['effective_through' => '2026-12-31'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_through');
        $this->withHeaders($headers)->postJson($withholdingUrl, $annualAssignment + ['opening' => array_replace($opening, ['covered_through' => '2026-08-01'])])
            ->assertUnprocessable()->assertJsonValidationErrors('opening.covered_through');
        $annualResult = $this->withHeaders($headers)->postJson($withholdingUrl, $annualAssignment + ['opening' => $opening])
            ->assertCreated()->assertJsonPath('data.effective_through', '2027-03-31')
            ->assertJsonPath('data.tax_table.withholding_basis', 'assessment_year')
            ->assertJsonPath('data.opening.taxable_pay', '1500000.000000');
        $annualUrl = $withholdingUrl.'/'.$annualResult->json('data.id');
        $annualUpdate = ['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'expected_version' => $annualResult->json('data.row_version')];
        $annualResult = $this->withHeaders($headers)->putJson($annualUrl, $annualUpdate + ['assessment_reference' => 'Updated assessment reference'])
            ->assertOk()->assertJsonPath('data.opening.reference', 'T-10 review');
        $this->withHeaders($headers)->putJson($annualUrl, $annualUpdate + ['opening' => null])->assertConflict();
        $this->withHeaders($headers)->putJson($annualUrl, array_replace($annualUpdate, ['expected_version' => $annualResult->json('data.row_version'), 'opening' => null]))
            ->assertOk()->assertJsonPath('data.opening', null);
        $this->withHeaders($headers)->putJson('/api/v1/payroll/tax-tables/'.$annualTable->json('data.id'), [
            'tenant_id' => $tenantId, 'expected_version' => $annualTable->json('data.row_version'), 'effective_from' => '2027-04-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('withholding_basis');

        $formula = array_replace($validTax, [
            'code' => 'WHOLE-INCOME', 'name' => 'Whole taxable pay', 'employee_only' => true, 'calculation_method' => 'whole_income',
            'brackets' => [
                ['bracket_order' => 1, 'threshold_from' => '0', 'threshold_to' => '83333', 'rate_percentage' => '6', 'fixed_deduction' => '0'],
                ['bracket_order' => 2, 'threshold_from' => '83333', 'rate_percentage' => '18', 'fixed_deduction' => '10000'],
            ],
        ]);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $formula + ['standard_personal_relief' => '1000'])
            ->assertUnprocessable()->assertJsonValidationErrors('standard_personal_relief');
        $incomplete = $formula;
        unset($incomplete['brackets'][1]['fixed_deduction']);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $incomplete)
            ->assertUnprocessable()->assertJsonValidationErrors('brackets.1.fixed_deduction');
        $gap = $formula;
        $gap['brackets'][1]['threshold_from'] = '83334';
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $gap)
            ->assertUnprocessable()->assertJsonValidationErrors('brackets.1.threshold_from');
        $cap = $formula;
        $cap['brackets'][1]['threshold_to'] = '125000';
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $cap)
            ->assertUnprocessable()->assertJsonValidationErrors('brackets.1.threshold_to');
        $whole = $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $formula)
            ->assertCreated()->assertJsonPath('data.calculation_method', 'whole_income')
            ->assertJsonPath('data.brackets.0.fixed_deduction', '0.000000')
            ->assertJsonPath('data.brackets.1.fixed_deduction', '10000.000000');
        $wholeUrl = '/api/v1/payroll/tax-tables/'.$whole->json('data.id');
        $wholeUpdate = ['tenant_id' => $tenantId, 'expected_version' => $whole->json('data.row_version')];
        $this->withHeaders($headers)->putJson($wholeUrl, $wholeUpdate + ['calculation_method' => 'marginal'])
            ->assertUnprocessable()->assertJsonValidationErrors('brackets');
        $this->withHeaders($headers)->putJson($wholeUrl, $wholeUpdate + ['name' => 'Renamed formula'])
            ->assertOk()->assertJsonPath('data.calculation_method', 'whole_income')
            ->assertJsonPath('data.brackets.1.fixed_deduction', '10000.000000');
        $wholeUpdate['expected_version']++;
        $formula['brackets'][1]['fixed_deduction'] = '10001';
        $this->withHeaders($headers)->putJson($wholeUrl, $wholeUpdate + ['brackets' => $formula['brackets']])
            ->assertOk()->assertJsonPath('data.brackets.1.fixed_deduction', '10001.000000')
            ->assertJsonMissingPath('data.brackets.1.fixed_deduction.tenant_id');

        // 5. Create Pay Period
        $mayPeriod = [
            'tenant_id' => $tenantId,
            'name' => 'May 2026 Monthly',
            'cycle_type' => 'monthly',
            'period_start' => '2026-05-01',
            'period_end' => '2026-05-31',
            'payout_date' => '2026-05-31',
            'total_working_days' => 21,
        ];
        $periodResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/periods', $mayPeriod);
        $periodResp->assertStatus(201);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/periods', $mayPeriod)
            ->assertUnprocessable()->assertJsonValidationErrors('period_start');
        $periodId = $periodResp->json('data.id');
        $otherPeriod = $this->withHeaders($headers)->postJson('/api/v1/payroll/periods', [
            'tenant_id' => $tenantId,
            'name' => 'June 2026 Monthly',
            'cycle_type' => 'monthly',
            'period_start' => '2026-06-01',
            'period_end' => '2026-06-30',
            'payout_date' => '2026-06-30',
            'total_working_days' => 22,
        ])->assertCreated()->json('data.id');
        $this->withHeaders($headers)->getJson("/api/v1/payroll/periods?tenant_id={$tenantId}&search=May&per_page=1")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $periodId);
        $this->withHeaders($headers)->getJson("/api/v1/payroll/periods?tenant_id={$tenantId}&per_page=1&page=2")
            ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.id', $periodId);

        // 6. Create Pay Run
        $payRunResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs', [
            'tenant_id' => $tenantId,
            'pay_period_id' => $periodId,
            'salary_structure_id' => $structId,
        ]);
        $payRunResp->assertStatus(201);
        $payRunId = $payRunResp->json('data.id');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs', [
            'tenant_id' => $tenantId,
            'pay_period_id' => $otherPeriod,
        ])->assertCreated();
        $this->withHeaders($headers)->getJson("/api/v1/payroll/pay-runs?tenant_id={$tenantId}&pay_period_id={$periodId}&per_page=1")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $payRunId);

        // 7. Calculate Pay Run via API (with optimistic concurrency check)
        $payRunVersion = (int) $payRunResp->json('data.row_version');
        foreach (['calculate', 'approve', 'pay', 'reverse'] as $action) {
            $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/{$action}", [
                'tenant_id' => $tenantId,
                'reason' => 'Payroll review',
            ])->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        }
        $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/calculate", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion + 99,
        ])->assertStatus(409);

        $calcResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/calculate", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion,
        ]);
        $calcResp->assertStatus(200);
        $this->assertSame(PayRunStatus::Calculated->value, $calcResp->json('data.status'));
        $this->assertSame(1, $calcResp->json('data.total_employees'));
        $payRunVersion = (int) $calcResp->json('data.row_version');

        // 7b. Recalculate Pay Run (verifies draft payslip + item replacement under restrictOnDelete)
        $recalcResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/calculate", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion,
        ]);
        $recalcResp->assertStatus(200);
        $this->assertSame(PayRunStatus::Calculated->value, $recalcResp->json('data.status'));
        $this->assertSame(1, $recalcResp->json('data.total_employees'));
        $payRunVersion = (int) $recalcResp->json('data.row_version');

        // 8. Approve Pay Run
        $appResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/approve", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion,
        ]);
        $appResp->assertStatus(200);
        $this->assertSame(PayRunStatus::Approved->value, $appResp->json('data.status'));
        $payRunVersion = (int) $appResp->json('data.row_version');

        // 9. Pay and Post to GL
        $payResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/pay", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion,
        ]);
        $payResp->assertStatus(200);
        $this->assertSame(PayRunStatus::Paid->value, $payResp->json('data.status'));
        $payRunVersion = (int) $payResp->json('data.row_version');
        $this->withHeaders($headers)->getJson("/api/v1/payroll/pay-runs?tenant_id={$tenantId}&pay_period_id={$periodId}")
            ->assertOk()->assertJsonPath('data.0.finance_journal.journal_number', 'JRN-API-101')
            ->assertJsonPath('data.0.finance_journal.reversals', []);

        // 10. List Payslips
        $slipResp = $this->withHeaders($headers)->getJson("/api/v1/payroll/payslips?tenant_id={$tenantId}&pay_run_id={$payRunId}");
        $slipResp->assertStatus(200);
        $this->assertCount(1, $slipResp->json('data'));
        $slipId = $slipResp->json('data.0.id');

        // 11. View Individual Payslip
        $showSlip = $this->withHeaders($headers)->getJson("/api/v1/payroll/payslips/{$slipId}?tenant_id={$tenantId}");
        $showSlip->assertStatus(200);
        $this->assertNotEmpty($showSlip->json('data.items'));
        $this->assertEqualsCanonicalizing(['id', 'employee_number', 'display_name'], array_keys($showSlip->json('data.employee')));
        $showSlip->assertJsonPath('data.monthly_withholding.month_start', '2026-05-01')
            ->assertJsonMissingPath('data.monthly_withholding.cumulative_taxable')
            ->assertJsonMissingPath('data.monthly_withholding.cumulative_withholding')
            ->assertJsonPath('data.withholding_source.tax_table_code', 'MONTHLY')
            ->assertJsonMissingPath('data.withholding_source.assessment_reference');
        $runNumber = $payRunResp->json('data.pay_run_number');
        $this->withHeaders($headers)->getJson("/api/v1/payroll/payslips?tenant_id={$tenantId}&search={$runNumber}")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $slipId);
        $this->withHeaders($headers)->getJson("/api/v1/payroll/payslips?tenant_id={$tenantId}&search=unmatched-statement")
            ->assertOk()->assertJsonPath('total', 0);

        $arrearsEmployeeQuery = http_build_query(['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'search' => $employee->employee_number]);
        $this->withTenantExecutionContext($tenantId, fn () => $employee->update(['status' => EmployeeStatus::Terminated, 'resigned_date' => '2026-05-31']));
        $formerEmployee = $this->withHeaders($headers)->getJson('/api/v1/payroll/adjustments/retroactive-employees?'.$arrearsEmployeeQuery)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $employee->id)->json('data.0');
        $this->assertEqualsCanonicalizing(['id', 'employee_number', 'display_name'], array_keys($formerEmployee));
        $this->withHeaders($headers)->getJson('/api/v1/payroll/employees/lookup?'.$arrearsEmployeeQuery)
            ->assertOk()->assertJsonPath('total', 0);
        $this->withTenantExecutionContext($tenantId, fn () => $employee->update(['status' => EmployeeStatus::Active, 'resigned_date' => null]));

        // 12. Reverse Pay Run
        $revResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/reverse", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion,
            'reason' => 'Audit review reversal',
        ]);
        $revResp->assertStatus(200);
        $this->assertSame(PayRunStatus::Reversed->value, $revResp->json('data.status'));
        $this->assertTrue($fakeFinance->reversed);
        $this->withHeaders($headers)->getJson('/api/v1/payroll/adjustments/retroactive-employees?'.$arrearsEmployeeQuery)
            ->assertOk()->assertJsonPath('total', 0);

        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs', [
            'tenant_id' => $tenantId, 'pay_period_id' => $periodId, 'pay_run_type' => 'correction',
        ])->assertUnprocessable()->assertJsonValidationErrors('pay_run_type');
        $replacementPath = "/api/v1/payroll/pay-runs/{$payRunId}/replacement";
        $replacementRequest = ['tenant_id' => $tenantId, 'expected_version' => (int) $revResp->json('data.row_version')];
        $this->withHeaders($headers)->postJson($replacementPath, array_replace($replacementRequest, ['expected_version' => $payRunVersion]))
            ->assertConflict();
        $replacement = $this->withHeaders($headers)->postJson($replacementPath, $replacementRequest)
            ->assertCreated()->assertJsonPath('data.pay_run_type', 'correction')
            ->assertJsonPath('data.replacement_source.original.id', $payRunId)->json('data');
        $this->withHeaders($headers)->postJson($replacementPath, $replacementRequest)
            ->assertOk()->assertJsonPath('data.id', $replacement['id']);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/'.$replacement['id'].'/calculate', [
            'tenant_id' => $tenantId, 'expected_version' => $replacement['row_version'],
        ])->assertOk()->assertJsonPath('data.total_employees', 1);

        // 13. Loan Application, Approval, and Disbursement API
        $loanResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/loans', [
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'loan_type' => 'loan',
            'principal_amount' => 50000,
            'term_months' => 10,
            'annual_interest_rate' => 0,
            'notes' => 'API test loan',
        ]);
        $loanResp->assertStatus(201);
        $loanId = $loanResp->json('data.id');
        $draftLoanVersion = (int) $loanResp->json('data.row_version');
        $this->assertSame('draft', $loanResp->json('data.status'));

        // List Loans
        $listLoansResp = $this->withHeaders($headers)->getJson("/api/v1/payroll/loans?tenant_id={$tenantId}&per_page=1000");
        $listLoansResp->assertOk()->assertJsonPath('data.per_page', 100)->assertJsonPath('data.data.0.id', $loanId);
        $this->assertEqualsCanonicalizing(['id', 'employee_number', 'display_name'], array_keys($listLoansResp->json('data.data.0.employee')));

        // Approve Loan
        $this->withHeaders($headers)->postJson("/api/v1/payroll/loans/{$loanId}/approve", [
            'tenant_id' => $tenantId,
        ])->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $apprLoanResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/loans/{$loanId}/approve", [
            'tenant_id' => $tenantId,
            'expected_version' => $draftLoanVersion,
        ]);
        $apprLoanResp->assertStatus(200);
        $this->assertSame('approved', $apprLoanResp->json('data.status'));

        // Disburse Loan
        $this->withHeaders($headers)->postJson("/api/v1/payroll/loans/{$loanId}/disburse", [
            'tenant_id' => $tenantId,
            'disbursed_date' => '2026-06-01',
            'expected_version' => $draftLoanVersion,
        ])->assertConflict();
        $disbLoanResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/loans/{$loanId}/disburse", [
            'tenant_id' => $tenantId,
            'disbursed_date' => '2026-06-01',
            'expected_version' => (int) $apprLoanResp->json('data.row_version'),
        ]);
        $disbLoanResp->assertStatus(200);
        $this->assertSame('active', $disbLoanResp->json('data.status'));
        $this->withHeaders($headers)->postJson("/api/v1/payroll/loans/{$loanId}/cancel", [
            'tenant_id' => $tenantId,
            'reason' => 'Outdated approval version',
            'expected_version' => (int) $apprLoanResp->json('data.row_version'),
        ])->assertConflict();

        // 14. Retroactive Arrears API
        $retroResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments/calculate-retro-arrears', [
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'effective_from_date' => '2026-05-01',
            'target_pay_period_id' => $periodId,
        ]);
        $retroResp->assertOk()->assertJsonPath('data', null);

        $employeeLookup = http_build_query(['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'search' => $employee->employee_number]);
        $identity = $this->withHeaders($headers)->getJson('/api/v1/payroll/employees/lookup?'.$employeeLookup)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $employee->id)->json('data.0');
        $this->assertEqualsCanonicalizing(['id', 'employee_number', 'display_name'], array_keys($identity));

        $adjustment = [
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'adjustment_type' => 'reimbursement',
            'amount' => '125.50',
            'effective_pay_period_id' => $otherPeriod,
            'reason' => 'Approved reimbursement',
        ];
        $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', array_replace($adjustment, ['employee_id' => 999999999]))
            ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', array_replace($adjustment, ['effective_pay_period_id' => 999999999]))
            ->assertUnprocessable()->assertJsonValidationErrors('effective_pay_period_id');
        $storedAdjustment = $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', $adjustment)
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data');
        $cancelAdjustmentPath = '/api/v1/payroll/adjustments/'.$storedAdjustment['id'].'/cancel';
        $this->withHeaders($headers)->patchJson($cancelAdjustmentPath, [
            'tenant_id' => $tenantId, 'expected_version' => $storedAdjustment['row_version'] + 1,
        ])->assertConflict();
        $this->withHeaders($headers)->patchJson($cancelAdjustmentPath, [
            'tenant_id' => $tenantId, 'expected_version' => $storedAdjustment['row_version'],
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $expenseReimbursement = array_replace($adjustment, [
            'adjustment_type' => 'employer_expense_reimbursement', 'reason' => 'Reviewed employer expense receipt TEST-15',
        ]);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', array_replace($expenseReimbursement, ['amount' => '125.501']))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', array_replace($expenseReimbursement, ['reason' => '']))
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', $expenseReimbursement + ['salary_component_id' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('salary_component_id');
        $excluded = $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', $expenseReimbursement)->assertCreated()
            ->assertJsonPath('data.adjustment_type', 'employer_expense_reimbursement')->json('data');
        $this->withHeaders($headers)->patchJson('/api/v1/payroll/adjustments/'.$excluded['id'].'/cancel', [
            'tenant_id' => $tenantId, 'expected_version' => $excluded['row_version'],
        ])->assertOk();

        $bonus = $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', array_replace($adjustment, [
            'adjustment_type' => 'bonus', 'reason' => 'Approved one-time bonus',
        ]))->assertCreated()->json('data');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs', [
            'tenant_id' => $tenantId, 'pay_period_id' => $otherPeriod, 'pay_run_type' => 'bonus',
        ])->assertUnprocessable()->assertJsonValidationErrors('pay_run_type');
        $offCycle = [
            'tenant_id' => $tenantId,
            'pay_period_id' => $otherPeriod,
            'pay_run_type' => 'bonus',
            'adjustments' => [['id' => $bonus['id'], 'expected_version' => $bonus['row_version']]],
            'withholding_tax' => '25.00',
            'employee_contribution' => '10.00',
            'employer_contribution' => '12.00',
            'assessment_reference' => 'Reviewed supplemental assessment 1',
        ];
        $projection = [
            'tax_table_id' => $annualTable->json('data.id'), 'projected_regular_pay' => '0',
            'projected_regular_tax' => '0', 'projected_lump_sum_pay' => '0',
        ];
        $lookup = http_build_query(['tenant_id' => $tenantId, 'withholding_basis' => 'assessment_year', 'active_only' => true]);
        $this->withHeaders($headers)->getJson('/api/v1/payroll/tax-tables?'.$lookup)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.code', 'ANNUAL');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/off-cycle', $offCycle + ['lump_sum' => $projection])
            ->assertUnprocessable()->assertJsonValidationErrors('withholding_tax');
        $assessedBonus = array_diff_key($offCycle, ['withholding_tax' => true]);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/off-cycle', $assessedBonus + ['lump_sum' => array_replace($projection, ['projected_regular_tax' => '1'])])
            ->assertUnprocessable()->assertJsonValidationErrors('lump_sum.projected_regular_tax');
        $assessedDraft = $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/off-cycle', $assessedBonus + ['lump_sum' => $projection])
            ->assertCreated()->assertJsonPath('data.total_tax', '0.000000')->json('data');
        $this->withHeaders($headers)->getJson("/api/v1/payroll/pay-runs?tenant_id={$tenantId}&pay_period_id={$otherPeriod}")
            ->assertOk()->assertJsonPath('data.0.lump_sum_withholding.tax_table_code', 'ANNUAL');
        $this->withHeaders($headers)->getJson('/api/v1/payroll/payslips/'.$assessedDraft['payslips'][0]['id']."?tenant_id={$tenantId}")
            ->assertOk()->assertJsonPath('data.lump_sum_withholding.year_start', '2026-04-01')
            ->assertJsonMissingPath('data.lump_sum_withholding.estimated_annual_pay');
        $this->withHeaders($headers)->deleteJson('/api/v1/payroll/pay-runs/'.$assessedDraft['id'].'/off-cycle', [
            'tenant_id' => $tenantId, 'expected_version' => $assessedDraft['row_version'],
        ])->assertNoContent();

        $employerTable = array_replace($annual, ['code' => 'EMPLOYER-BONUS', 'withholding_basis' => 'employer_lump_sum']);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', array_replace($employerTable, ['employee_only' => false]))
            ->assertUnprocessable()->assertJsonValidationErrors('employee_only');
        $employerTableId = $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $employerTable)
            ->assertCreated()->assertJsonPath('data.withholding_basis', 'employer_lump_sum')->json('data.id');
        $this->withHeaders($headers)->getJson('/api/v1/payroll/tax-tables?'.$lookup)
            ->assertOk()->assertJsonPath('total', 2);
        $this->withHeaders($headers)->getJson('/api/v1/payroll/tax-tables?'.$lookup.'&for_assignment=1')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.code', 'ANNUAL');
        $this->withHeaders($headers)->postJson($withholdingUrl, array_replace($annualAssignment, ['tax_table_id' => $employerTableId]))
            ->assertUnprocessable()->assertJsonValidationErrors('tax_table_id');

        $bonusDraft = $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/off-cycle', $offCycle)
            ->assertCreated()->assertJsonPath('data.status', 'calculated')
            ->assertJsonPath('data.payslips.0.prorated_basic_salary', '0.000000')
            ->assertJsonPath('data.total_gross_pay', '125.500000')->assertJsonPath('data.total_net_pay', '90.500000')->json('data');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/off-cycle', $offCycle)->assertConflict();
        $offCycleDraftPath = '/api/v1/payroll/pay-runs/'.$bonusDraft['id'].'/off-cycle';
        $this->withHeaders($headers)->deleteJson($offCycleDraftPath, [
            'tenant_id' => $tenantId, 'expected_version' => $bonusDraft['row_version'] + 1,
        ])->assertConflict();
        $this->withHeaders($headers)->deleteJson($offCycleDraftPath, [
            'tenant_id' => $tenantId, 'expected_version' => $bonusDraft['row_version'],
        ])->assertNoContent();
        $reviewedRun = $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/off-cycle', $offCycle)->assertCreated()->json('data');
        $reviewedPath = '/api/v1/payroll/pay-runs/'.$reviewedRun['id'];
        $approvedBonus = $this->withHeaders($headers)->postJson($reviewedPath.'/approve', [
            'tenant_id' => $tenantId, 'expected_version' => $reviewedRun['row_version'],
        ])->assertOk()->json('data');
        $this->withHeaders($headers)->postJson($reviewedPath.'/pay', [
            'tenant_id' => $tenantId, 'expected_version' => $approvedBonus['row_version'],
        ])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertDatabaseHas('payroll_adjustments', ['id' => $bonus['id'], 'status' => 'applied']);

        // 15. Unprivileged user is rejected with 403 by tenant.permission middleware
        $unprivEmail = 'payroll-unpriv-'.Str::lower(Str::random(8)).'@example.test';
        $unprivUserId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => $unprivEmail,
            'password' => 'secret-password',
        ]);
        DB::table('user_organization_units')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'user_id' => $unprivUserId,
            'status' => 'active',
            'is_default' => true,
            'default_marker' => 'default',
            'row_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        TenantAuthenticationFixture::provision($tenantId, $unprivUserId, $unprivEmail);
        $unprivToken = (string) $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $orgUnitId,
            'identifier' => $unprivEmail,
            'password' => 'secret-password',
        ])->assertOk()->json('token');

        $this->withHeaders([
            'Authorization' => "Bearer {$unprivToken}",
            'X-Tenant-Id' => (string) $tenantId,
        ])->getJson("/api/v1/payroll/components?tenant_id={$tenantId}")->assertStatus(403);

        // 16. Granular permission check: user with only payroll.view can read pay-runs but cannot create/calculate
        $viewEmail = 'payroll-view-'.Str::lower(Str::random(8)).'@example.test';
        $viewUserId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => $viewEmail,
            'password' => 'secret-password',
        ]);
        DB::table('user_organization_units')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'user_id' => $viewUserId,
            'status' => 'active',
            'is_default' => true,
            'default_marker' => 'default',
            'row_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        TenantAuthenticationFixture::provision($tenantId, $viewUserId, $viewEmail);
        $guardName = UserGuard::TENANT_API;
        $roleName = 'Payroll View Only '.Str::upper(Str::random(4));
        $viewOnlyRoleId = (int) DB::table('roles')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => $roleName,
            'active_name_key' => Str::lower($roleName),
            'guard_name' => $guardName,
            'is_system' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $viewPermId = (int) DB::table('permissions')
            ->where('tenant_id', $tenantId)
            ->where('guard_name', $guardName)
            ->where('name', 'payroll.view')
            ->value('id');
        DB::table('role_permissions')->insert([
            'tenant_id' => $tenantId,
            'role_id' => $viewOnlyRoleId,
            'permission_id' => $viewPermId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_roles')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $viewUserId,
            'role_id' => $viewOnlyRoleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $viewToken = (string) $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $orgUnitId,
            'identifier' => $viewEmail,
            'password' => 'secret-password',
        ])->assertOk()->json('token');

        $this->withHeaders([
            'Authorization' => "Bearer {$viewToken}",
            'X-Tenant-Id' => (string) $tenantId,
        ])->getJson("/api/v1/payroll/pay-runs?tenant_id={$tenantId}")->assertOk();
        $this->withHeaders([
            'Authorization' => "Bearer {$viewToken}",
            'X-Tenant-Id' => (string) $tenantId,
        ])->getJson('/api/v1/payroll/employees/lookup?'.$employeeLookup)->assertForbidden();

        $this->withHeaders([
            'Authorization' => "Bearer {$viewToken}",
            'X-Tenant-Id' => (string) $tenantId,
        ])->postJson($terminalAssessmentPath, $terminalBenefit)->assertForbidden();

        $this->withHeaders([
            'Authorization' => "Bearer {$viewToken}",
            'X-Tenant-Id' => (string) $tenantId,
        ])->postJson("/api/v1/payroll/pay-runs?tenant_id={$tenantId}", [
            'pay_period_id' => $periodId,
            'salary_structure_id' => $structId,
        ])->assertStatus(403);

        // 16. Soft-delete an unused Salary Structure and verify child items remain intact for audit
        $tempStructResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/structures', [
            'tenant_id' => $tenantId,
            'code' => 'TEMP-DEL',
            'name' => 'Temporary Structure',
            'cycle_type' => 'monthly',
            'items' => [
                [
                    'salary_component_id' => $compId,
                    'calculation_type' => 'fixed',
                    'amount_or_rate' => 5000,
                    'sort_order' => 1,
                ],
            ],
        ]);
        $tempStructResp->assertStatus(201);
        $tempStructId = (int) $tempStructResp->json('data.id');

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/payroll/structures/{$tempStructId}?tenant_id={$tenantId}")
            ->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->withHeaders($headers)
            ->deleteJson("/api/v1/payroll/structures/{$tempStructId}?tenant_id={$tenantId}", [
                'expected_version' => $tempStructResp->json('data.row_version'),
            ])
            ->assertOk();

        $this->assertSoftDeleted('payroll_salary_structures', ['id' => $tempStructId]);
        $this->assertDatabaseHas('payroll_salary_structure_items', ['salary_structure_id' => $tempStructId]);

        $legacyRun = $this->withTenantExecutionContext($tenantId, fn () => PayrollPayRun::query()->create([
            'tenant_id' => $tenantId, 'pay_period_id' => $periodId, 'pay_run_number' => 'PR-TENANT-HISTORY',
            'status' => PayRunStatus::Draft, 'pay_run_type' => 'standard',
        ]));
        $this->withHeaders($headers)->getJson("/api/v1/payroll/pay-runs/{$legacyRun->id}?tenant_id={$tenantId}")
            ->assertOk()->assertJsonPath('data.organization_unit_id', null);
        $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$legacyRun->id}/calculate", [
            'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'expected_version' => $legacyRun->fresh()->row_version,
        ])->assertNotFound();

        $closeFixture = $this->withHeaders($headers)->postJson('/api/v1/payroll/periods', [
            'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'name' => 'Closable September',
            'cycle_type' => 'monthly', 'period_start' => '2026-09-01', 'period_end' => '2026-09-30',
            'payout_date' => '2026-09-30', 'total_working_days' => 22,
        ])->assertCreated()->json('data');
        $closePath = '/api/v1/payroll/periods/'.$closeFixture['id'];
        $transition = ['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'expected_version' => 1];
        $this->withHeaders($headers)->postJson($closePath.'/close', $transition + ['reason' => 'Reviewed all September payroll'])
            ->assertOk()->assertJsonPath('data.is_closed', true)->assertJsonPath('data.row_version', 2);
        $openFilter = http_build_query(['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'search' => 'Closable September', 'open_only' => 1]);
        $this->withHeaders($headers)->getJson('/api/v1/payroll/periods?'.$openFilter)
            ->assertOk()->assertJsonPath('total', 0);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs', [
            'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'pay_period_id' => $closeFixture['id'],
        ])->assertUnprocessable()->assertJsonValidationErrors('pay_period_id');
        $this->withHeaders($headers)->postJson($closePath.'/reopen', $transition + ['reason' => 'Reviewed correction'])
            ->assertConflict();
        $this->withHeaders($headers)->postJson($closePath.'/reopen', array_replace($transition, ['expected_version' => 2, 'reason' => 'Reviewed correction']))
            ->assertOk()->assertJsonPath('data.is_closed', false)->assertJsonPath('data.row_version', 3);
        $this->withHeaders($headers)->getJson('/api/v1/payroll/periods?'.$openFilter)
            ->assertOk()->assertJsonPath('total', 1);
        $this->withHeaders($headers)->getJson($closePath.'/events?'.http_build_query($transition))
            ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.reason', 'Reviewed correction')
            ->assertJsonPath('data.1.is_closed', true);

        $emptyRun = $this->withTenantExecutionContext($tenantId, fn () => PayrollPayRun::query()->create([
            'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'pay_period_id' => $closeFixture['id'],
            'pay_run_number' => 'PR-NO-PAYSLIPS', 'status' => PayRunStatus::Calculated, 'pay_run_type' => 'standard',
        ])->refresh());
        $emptyQuery = http_build_query(['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'pay_period_id' => $closeFixture['id']]);
        $this->withHeaders($headers)->getJson('/api/v1/payroll/pay-runs?'.$emptyQuery)
            ->assertOk()->assertJsonPath('data.0.payslips_exists', false)
            ->assertJsonPath('data.0.posting_blocker', fn ($message) => str_contains($message, 'No employee payslips'));
        $this->withHeaders($headers)->getJson('/api/v1/payroll/pay-runs/'.$emptyRun->id.'?'.$emptyQuery)
            ->assertOk()->assertJsonPath('data.payslips_exists', false);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/'.$emptyRun->id.'/approve', [
            'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'expected_version' => $emptyRun->row_version,
        ])->assertUnprocessable()->assertJsonValidationErrors('pay_run');

        $this->withTenantExecutionContext($tenantId, fn () => $employee->delete());
        $historicEmployeeSearch = http_build_query(['tenant_id' => $tenantId, 'search' => $employee->employee_number, 'status' => 'reversed']);
        $this->withHeaders($headers)->getJson('/api/v1/payroll/payslips?'.$historicEmployeeSearch)
            ->assertOk()->assertJsonPath('data.0.id', $slipId)->assertJsonPath('data.0.employee.id', $employee->id);
    }

    private function scope(): array
    {
        $suffix = Str::upper(Str::random(8));
        $currencyId = CurrencyFixture::create([
            'name' => "API Currency {$suffix}",
            'symbol' => 'A',
        ]);
        $tenantId = (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => "TEN-API-{$suffix}",
            'name' => "API Tenant {$suffix}",
            'slug' => 'api-'.Str::lower($suffix),
            'status' => 'active',
            'status_changed_at' => now(),
            'base_currency_id' => $currencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $organizationId = (int) OrganizationUnitFixture::create([
            'tenant_id' => $tenantId,
            'name' => "API Org {$suffix}",
            'code' => "ORG-{$suffix}",
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ActiveTenantSubscriptionFixture::create($tenantId);

        return [$tenantId, $organizationId, $currencyId];
    }
}
