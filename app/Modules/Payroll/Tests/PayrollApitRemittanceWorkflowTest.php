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

use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Contracts\TenantAccessProvisionerInterface;
use Modules\Finance\Database\Seeders\FinanceSeeder;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Finance\Models\FinanceAccount;
use Modules\Finance\Models\FinanceAccountAssignment;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Finance\Models\FinancePostingProfile;
use Modules\Hr\DTOs\CreateEmployeeData;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Services\EmployeeCreationService;
use Modules\OrganizationUnit\Models\OrganizationUnitLegalProfileModel;
use Modules\Payroll\DTOs\CreateOffCyclePayRunData;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Enums\PayrollCycleType;
use Modules\Payroll\Enums\PayrollPaymentMethod;
use Modules\Payroll\Enums\PayrollWithholdingBasis;
use Modules\Payroll\Enums\PayRunType;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollApitCertificate;
use Modules\Payroll\Models\PayrollApitCertificateEvidenceRevision;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollEmployeeWithholdingAssignment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollSalaryStructure;
use Modules\Payroll\Models\PayrollTaxTable;
use Modules\Payroll\Services\PayrollAuthorizationService;
use Modules\Payroll\Services\PayrollJournalPostingService;
use Modules\Payroll\Services\PayRunExecutionService;
use Modules\Tenant\Models\TenantModel;
use Modules\User\Models\PermissionModel;
use Modules\User\Models\UserOrganizationUnitModel;
use Modules\User\Models\UserPermissionModel;
use Modules\User\Models\UserRoleModel;
use Modules\User\Services\UserAccessResolver;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\CurrencyFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantAuthenticationFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class PayrollApitRemittanceWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_posted_tax_is_allocated_atomically_and_audited_through_both_reversals(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        [$scope, $other, $actor, $run, $account, $expense, $bank, $currency] = $this->financeFixture();
        $tenantId = $scope['tenant_id'];
        $runPath = '/api/v1/payroll/pay-runs/'.$run->id;
        $path = $runPath.'/apit-remittances';
        $query = '?'.http_build_query($scope);
        $this->getJson($path.'/employees?'.http_build_query(array_replace($scope, ['organization_unit_id' => $other])))->assertNotFound();
        $employees = $this->getJson($path.'/employees'.$query)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('row_version', $run->row_version)->assertJsonPath('data.0.due', '100.000000')
            ->assertJsonPath('data.1.due', '100.000000')->json('data');
        self::assertSame('100.000000', $run->total_tax);

        $receipt = $scope + [
            'journal_type' => 'payment', 'journal_date' => '2026-12-18', 'currency_id' => $currency,
            'description' => 'Tax and other payments from a single Finance voucher',
            'lines' => [
                ['line_number' => 1, 'account_id' => $account, 'debit' => '150'],
                ['line_number' => 2, 'account_id' => $expense, 'debit' => '30'],
                ['line_number' => 3, 'account_id' => $bank, 'credit' => '125'],
                ['line_number' => 4, 'account_id' => $bank, 'credit' => '55'],
            ],
        ];
        foreach (['2026-12-17', '2026-12-18'] as $date) {
            $receipt['journal_date'] = $date;
            $journal = $this->postJson('/api/v1/finance/journals', $receipt)->assertCreated()->json('data');
            $finance = '/api/v1/finance/journals/'.$journal['id'];
            $this->postJson($finance.'/post', $scope)->assertOk();
        }
        $candidate = $this->getJson($path.'/finance-payments'.$query)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.available', '150.000000')->assertJsonCount(2, 'data.0.funding_lines')->json('data.0');
        $match = $scope + [
            'expected_version' => $run->row_version,
            'liability_line_id' => $candidate['id'], 'funding_line_id' => $candidate['funding_lines'][0]['id'],
            'reference' => 'IRD-REM-2026-12',
        ];
        $allocation = fn (int $employee, string $amount): array => ['payslip_id' => $employees[$employee]['id'], 'amount' => $amount];
        $this->postJson($path, $match + ['allocations' => [$allocation(0, '10'), $allocation(1, '110')]])
            ->assertUnprocessable()->assertJsonValidationErrors('allocations.1.amount');
        $this->getJson($path.'/history'.$query)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('row_version', $run->row_version);
        $this->postJson($path, array_replace($match, ['funding_line_id' => $candidate['funding_lines'][1]['id']]) + ['allocations' => [$allocation(0, '56')]])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $journalCount = $this->withTenantExecutionContext($tenantId, fn () => FinanceJournalEntry::query()->count());
        $batch = $match + ['allocations' => [$allocation(0, '30'), $allocation(1, '40')]];
        $version = $this->postJson($path, $batch)->assertCreated()->assertJsonPath('row_version', $run->row_version + 1)->json('row_version');
        self::assertSame($journalCount, $this->withTenantExecutionContext($tenantId, fn () => FinanceJournalEntry::query()->count()));
        $this->postJson($path, $batch)->assertConflict();
        $this->postJson($path, array_replace($match, ['expected_version' => $version]) + ['allocations' => [$allocation(0, '10')]])->assertConflict();
        $this->getJson($path.'/employees'.$query.'&search=EMPLOYER')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.remitted', '40.000000')->assertJsonPath('data.0.outstanding', '60.000000');
        $this->getJson($path.'/finance-payments'.$query)->assertOk()->assertJsonPath('data.0.available', '80.000000')
            ->assertJsonPath('data.0.funding_lines.0.available', '55.000000');
        $history = $this->getJson($path.'/history'.$query)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.reference', 'IRD-REM-2026-12')->assertJsonPath('data.0.remittance_date', '2026-12-18')
            ->assertJsonPath('data.0.actor.id', $actor)->json('data');
        $this->verifyTerminalUsesSameBalance($scope, $candidate, $journal['journal_number']);
        $this->getJson($path.'/finance-payments'.$query)->assertOk()->assertJsonPath('data.0.available', '80.000000')
            ->assertJsonPath('data.0.funding_lines.0.available', '55.000000');

        $financialReversal = $scope + ['reversal_date' => '2026-12-18', 'reversal_reason' => 'Correct the payment voucher'];
        $this->postJson($finance.'/reverse', $financialReversal)->assertUnprocessable()->assertJsonValidationErrors('journal');
        $reason = ['reason' => 'Incorrect receipt allocation'];
        $this->postJson($runPath.'/reverse', $scope + $reason + ['expected_version' => $version])->assertConflict();
        foreach ($history as $entry) {
            $version = $this->postJson($path.'/'.$entry['id'].'/remove', $scope + $reason + ['expected_version' => $version])
                ->assertOk()->json('row_version');
        }
        $this->postJson($path.'/'.$history[0]['id'].'/remove', $scope + $reason + ['expected_version' => $version])->assertConflict();
        $this->getJson($path.'/employees'.$query)->assertOk()->assertJsonPath('data.0.outstanding', '100.000000');
        $this->getJson($path.'/finance-payments'.$query)->assertOk()->assertJsonPath('data.0.available', '150.000000')
            ->assertJsonPath('data.0.funding_lines.0.available', '125.000000');
        $this->postJson($finance.'/reverse', $financialReversal)->assertCreated();
        $this->getJson($path.'/finance-payments'.$query)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($runPath.'/reverse', $scope + $reason + ['expected_version' => $version])->assertOk();
        $this->getJson($path.'/history'.$query)->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.removal_reason', $reason['reason'])->assertJsonPath('data.2.removal_exists', true);
    }

    public function test_certificate_review_uses_march_payroll_and_april_remittance_with_masked_identity(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(CarbonImmutable::parse('2026-04-15 12:00:00', 'UTC'));
        [$scope, $other, $actor, $march, $account, , $bank, $currency] = $this->financeFixture('2026-03', '31');
        $tenant = $scope['tenant_id'];
        [$employeeSlip, $employerSlip, $aprilSlip] = $this->withTenantExecutionContext($tenant, function () use ($scope, $march, $actor): array {
            OrganizationUnitLegalProfileModel::query()->updateOrCreate($scope, [
                'legal_name' => 'Sample Employer Limited', 'tin' => '100987654', 'address_line_1' => 'Sample office',
            ]);
            $slips = $march->payslips()->with('employee')->get()->keyBy(fn ($slip) => $slip->employee->employee_number);
            $marchPeriod = $march->period()->sole();
            $april = PayrollPayPeriod::query()->create($scope + [
                'name' => 'April 2026', 'cycle_type' => PayrollCycleType::Monthly, 'period_start' => '2026-04-01',
                'period_end' => '2026-04-15', 'payout_date' => '2026-04-15', 'total_working_days' => 11,
            ]);
            $execution = app(PayRunExecutionService::class);
            $aprilSlip = null;
            foreach ([[$marchPeriod, AdjustmentType::EligibleMedicalReimbursement, '50'], [$april, AdjustmentType::Addition, '750']] as [$period, $type, $amount]) {
                $adjustment = PayrollAdjustment::query()->create($scope + [
                    'employee_id' => $slips['EMPLOYER']->employee_id, 'effective_pay_period_id' => $period->id,
                    'adjustment_type' => $type, 'amount' => $amount, 'reason' => 'Certificate test payroll evidence',
                ]);
                $run = $execution->createOffCycleRun($scope['tenant_id'], $scope['organization_unit_id'], $actor, new CreateOffCyclePayRunData(
                    $period->id, PayRunType::Supplementary, [$adjustment->id => $adjustment->row_version], '0', '0', '0', 'Reviewed tax',
                ));
                $execution->approvePayRun($run->id, $actor);
                $aprilSlip = $execution->payPayRun($run->id, $actor)->payslips()->sole();
            }

            return [$slips['EMPLOYEE'], $slips['EMPLOYER'], $aprilSlip];
        });
        $this->putJson('/api/v1/hr/employees/'.$employerSlip->employee_id.'/tax-identity', $scope + [
            'expected_version' => 0, 'legal_name' => 'Employee verified name', 'tin' => '012345678', 'identity_type' => 'nic',
            'identity_number' => '901234567V', 'evidence_reference' => 'Tax profile test', 'reviewed' => true,
        ])->assertOk();

        $report = '/api/v1/payroll/payslips/'.$employerSlip->id.'/apit-certificate-review';
        $query = '?'.http_build_query($scope + ['per_page' => 1]);
        $this->getJson($report.'?'.http_build_query(array_replace($scope, ['organization_unit_id' => $other])))->assertNotFound();
        $this->getJson($report.$query)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.assessment_start', '2025-04-01')->assertJsonPath('data.assessment_end', '2026-03-31')
            ->assertJsonPath('data.employee_tin_ending', '5678')->assertJsonPath('data.employer_tin_ending', '7654')
            ->assertDontSee('012345678')->assertDontSee('100987654')->assertDontSee('901234567V')
            ->assertJsonPath('data.recorded_service_from', '2026-03-01')->assertJsonPath('data.recorded_service_through', '2026-03-31')
            ->assertJsonPath('data.totals.taxable_cash', '1000.000000')->assertJsonPath('data.totals.excluded_benefits', '50.000000')
            ->assertJsonPath('data.totals.gross_taxable_remuneration', '1100.000000')->assertJsonPath('data.totals.tax_on_tax', '100.000000')
            ->assertJsonPath('data.totals.employee_withholding', '0.000000')->assertJsonPath('data.totals.unmatched', '100.000000')
            ->assertJsonPath('data.payslips.total', 2)->assertJsonCount(1, 'data.payslips.data');
        $this->getJson($report.$query.'&page=2')->assertOk()->assertJsonPath('data.payslips.data.0.amounts.excluded_benefits', '50.000000');
        $this->getJson('/api/v1/payroll/payslips/'.$aprilSlip->id.'/apit-certificate-review'.$query)->assertOk()
            ->assertJsonPath('data.assessment_start', '2026-04-01')->assertJsonPath('data.totals.taxable_cash', '750.000000');

        $receipt = $this->postJson('/api/v1/finance/journals', $scope + [
            'journal_type' => 'payment', 'journal_date' => '2026-04-15', 'currency_id' => $currency,
            'lines' => [
                ['line_number' => 1, 'account_id' => $account, 'debit' => '165'],
                ['line_number' => 2, 'account_id' => $bank, 'credit' => '165'],
            ],
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/finance/journals/'.$receipt['id'].'/post', $scope)->assertOk();
        $matches = '/api/v1/payroll/pay-runs/'.$march->id.'/apit-remittances';
        $this->postJson($matches, $scope + [
            'expected_version' => $march->row_version, 'reference' => 'March payroll APIT paid in April',
            'liability_line_id' => $receipt['lines'][0]['id'], 'funding_line_id' => $receipt['lines'][1]['id'],
            'allocations' => [
                ['payslip_id' => $employerSlip->id, 'amount' => '70.000001'],
                ['payslip_id' => $employeeSlip->id, 'amount' => '30'],
            ],
        ])->assertCreated();
        $this->getJson($report.$query)->assertOk()->assertJsonPath('data.totals.remitted', '70.000001')
            ->assertJsonPath('data.totals.unmatched', '29.999999');
        $this->getJson('/api/v1/payroll/payslips/'.$employeeSlip->id.'/apit-certificate-review'.$query)->assertOk()
            ->assertJsonPath('data.totals.tax_on_tax', '0.000000')->assertJsonPath('data.totals.employee_withholding', '100.000000')
            ->assertJsonPath('data.totals.remitted', '30.000000');

        $viewerEmail = 'payslip-view-only@example.test';
        $viewer = TenantUserFixture::create(['tenant_id' => $tenant, 'email' => $viewerEmail]);
        TenantAuthenticationFixture::provision($tenant, $viewer, $viewerEmail);
        $this->withTenantExecutionContext($tenant, function () use ($scope, $viewer): void {
            UserOrganizationUnitModel::query()->create($scope + ['user_id' => $viewer, 'status' => 'active', 'is_default' => true, 'default_marker' => 'default']);
            UserPermissionModel::query()->create([
                'tenant_id' => $scope['tenant_id'], 'user_id' => $viewer,
                'permission_id' => PermissionModel::query()->where('name', PayrollAuthorizationService::VIEW_PAYSLIPS)->sole()->id,
            ]);
        });
        $token = $this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => $viewerEmail, 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $this->withToken($token)->getJson('/api/v1/payroll/payslips/'.$employerSlip->id.$query)->assertOk();
        $this->getJson($report.$query)->assertForbidden();
        $this->withTenantExecutionContext($tenant, function () use ($scope, $viewer): void {
            UserPermissionModel::query()->create([
                'tenant_id' => $scope['tenant_id'], 'user_id' => $viewer,
                'permission_id' => PermissionModel::query()->where('name', PayrollAuthorizationService::REVIEW_APIT_CERTIFICATES)->sole()->id,
            ]);
        });
        app(UserAccessResolver::class)->forgetForUserTenant($viewer, $tenant);
        $this->getJson($report.$query)->assertOk();
        $this->getJson('/api/v1/payroll/payslips/'.$aprilSlip->id.'/apit-annual-review/statement'.$query)->assertOk()
            ->assertJsonPath('data.terminal', null)->assertJsonMissingPath('data.annual.E')->assertJsonMissingPath('data.annual.F');
        $this->getJson('/api/v1/payroll/payslips/'.$employerSlip->id.'/apit-annual-review/worksheet'.$query.'&schedule=01&reconciled=1')->assertForbidden();
        $this->putJson($report.'/evidence', $scope)->assertForbidden();
        $this->postJson($report.'/evidence/withdraw', $scope)->assertForbidden();
        $this->putJson($report.'/employer', $scope)->assertForbidden();
    }

    public function test_certificate_employment_evidence_is_dated_versioned_and_bound_to_the_paying_employer(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00', 'UTC'));
        [$scope, $other, $actor, $regular] = $this->financeFixture();
        [$first, $second, $profile] = $this->withTenantExecutionContext($scope['tenant_id'], function () use ($scope, $regular, $actor): array {
            $profile = OrganizationUnitLegalProfileModel::query()->updateOrCreate($scope, [
                'legal_name' => 'Example Employer', 'tin' => '100987654', 'address_line_1' => 'Example office',
            ]);
            $first = $regular->payslips()->whereRelation('employee', 'employee_number', 'EMPLOYEE')->sole();
            $period = PayrollPayPeriod::query()->create($scope + [
                'name' => 'Supplement on December 19', 'cycle_type' => PayrollCycleType::Monthly, 'period_start' => '2026-12-19',
                'period_end' => '2026-12-19', 'payout_date' => '2026-12-19', 'total_working_days' => 1,
            ]);
            $adjustment = PayrollAdjustment::query()->create($scope + [
                'employee_id' => $first->employee_id, 'effective_pay_period_id' => $period->id,
                'adjustment_type' => AdjustmentType::Addition, 'amount' => '50.00', 'reason' => 'Separate payout date',
            ]);
            $execution = app(PayRunExecutionService::class);
            $run = $execution->createOffCycleRun($scope['tenant_id'], $scope['organization_unit_id'], $actor, new CreateOffCyclePayRunData(
                $period->id, PayRunType::Supplementary, [$adjustment->id => $adjustment->row_version], '0', '0', '0', 'Reviewed tax',
            ));
            $execution->approvePayRun($run->id, $actor);
            $second = $execution->payPayRun($run->id, $actor)->payslips()->sole();

            return [$first, $second, $profile];
        });
        $firstPath = '/api/v1/payroll/payslips/'.$first->id.'/apit-certificate-review';
        $secondPath = '/api/v1/payroll/payslips/'.$second->id.'/apit-certificate-review';
        $query = '?'.http_build_query($scope);
        $token = $this->getJson($firstPath.$query)->assertOk()->assertJsonPath('data.employment_evidence', null)->json('data.employer_token');
        $primary = ['from' => '2026-12-01', 'through' => '2026-12-18', 'classification' => 'primary', 'evidence_reference' => 'APIT declaration 001'];
        $secondary = ['from' => '2026-12-19', 'through' => '2027-03-31', 'classification' => 'secondary', 'evidence_reference' => 'APIT declaration 002'];
        $initial = $scope + ['expected_version' => 0, 'pay_sheet_serial' => 'PAY-DEC-0042', 'reviewed' => true, 'employer_token' => $token, 'periods' => [$primary]];
        $this->putJson($firstPath.'/evidence', array_replace($initial, ['organization_unit_id' => $other]))->assertNotFound();
        $this->putJson($firstPath.'/evidence', array_replace($initial, ['periods' => [$primary, array_replace($secondary, ['from' => '2026-12-18'])]]))
            ->assertUnprocessable()->assertJsonValidationErrors('periods.1.from');
        $this->putJson($firstPath.'/evidence', array_replace($initial, ['periods' => [array_replace($primary, ['from' => '2026-03-31'])]]))
            ->assertUnprocessable()->assertJsonValidationErrors('periods.0.from');
        $this->putJson($firstPath.'/evidence', $initial)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.row_version', 1)->assertDontSee('100987654');
        $this->putJson($secondPath.'/evidence', $initial)->assertConflict();
        $this->getJson($secondPath.$query)->assertOk()->assertJsonPath('data.employment_classification', null)
            ->assertJsonPath('data.payslips.data.0.employment_classification', 'primary')
            ->assertJsonPath('data.payslips.data.1.employment_classification', null)
            ->assertSee('Employment evidence does not cover every payroll payout date shown in this review.');

        $this->putJson($secondPath.'/evidence', array_replace($initial, ['expected_version' => 1, 'periods' => [$secondary, $primary]]))
            ->assertOk()->assertJsonPath('data.periods.0.classification', 'primary')->assertJsonPath('data.row_version', 2);
        $this->getJson($firstPath.$query)->assertOk()->assertJsonPath('data.employment_classification', null)
            ->assertJsonPath('data.payslips.data.1.employment_classification', 'secondary')
            ->assertSee('Payroll includes both primary and secondary employment. Confirm the IRD certificate treatment for the separate periods.');

        $this->withTenantExecutionContext($scope['tenant_id'], function () use ($profile): void {
            $saved = PayrollApitCertificateEvidenceRevision::query()->where('row_version', 1)->sole();
            self::assertStringNotContainsString('APIT declaration 001', $saved->getRawOriginal('evidence'));
            self::assertStringNotContainsString('100987654', $saved->getRawOriginal('evidence'));
            $profile->update(['tin' => '100111222']);
        });
        $this->getJson($firstPath.$query)->assertOk()->assertJsonPath('data.employment_evidence_employer_changed', true)
            ->assertJsonPath('data.employment_evidence', null)->assertJsonPath('data.payslips.data.0.employment_classification', null);
        $this->putJson($firstPath.'/evidence', $initial)->assertConflict();
        $this->postJson($firstPath.'/evidence/withdraw', $scope + ['expected_version' => 2, 'reason' => 'Paying employer changed'])->assertConflict();
        $this->getJson($firstPath.'/evidence/history'.$query)->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.employer_tin_ending', '7654')->assertDontSee('100987654');

        $payerProof = $scope + [
            'expected_version' => 0, 'legal_name' => 'Original Company', 'tin' => '100987654', 'address' => 'Original office',
            'evidence_reference' => 'Approved original employer proof', 'reviewed' => true,
        ];
        $this->putJson($firstPath.'/employer', $payerProof)->assertOk();
        $this->putJson($secondPath.'/employer', array_replace($payerProof, [
            'expected_version' => 1, 'legal_name' => 'Successor Company', 'tin' => '100111222',
        ]))->assertOk();
        $newEmployer = $this->getJson($secondPath.$query)->assertOk()->assertJsonPath('data.employment_evidence', null)->json('data.employer_token');
        $replacement = array_replace($initial, [
            'expected_version' => 0, 'employer_token' => $newEmployer, 'pay_sheet_serial' => 'NEW-0042', 'periods' => [$secondary],
        ]);
        $this->putJson($secondPath.'/evidence', $replacement)->assertOk()->assertJsonPath('data.row_version', 3);
        $this->getJson($firstPath.$query)->assertOk()->assertJsonPath('data.employment_classification', 'primary')
            ->assertJsonPath('data.employment_evidence.row_version', 2);
        $this->getJson($secondPath.$query)->assertOk()->assertJsonPath('data.employment_classification', 'secondary')
            ->assertJsonPath('data.employment_evidence.row_version', 3);
        $firstAnnual = str_replace('apit-certificate-review', 'apit-annual-review', $firstPath);
        $secondAnnual = str_replace('apit-certificate-review', 'apit-annual-review', $secondPath);
        $this->getJson($firstAnnual.$query)->assertOk()->assertJsonPath('data.employer_name', 'Original Company')
            ->assertJsonPath('data.totals.primary', '100.000000');
        $this->getJson($secondAnnual.$query)->assertOk()->assertJsonPath('data.employer_name', 'Successor Company')
            ->assertJsonPath('data.employees.data.0.schedule', 'review');
        $history = $this->getJson($firstPath.'/evidence/history'.$query.'&per_page=1&page=2')->assertOk()->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.row_version', 2)->assertJsonPath('data.0.pay_sheet_serial', 'PAY-DEC-0042');
        $history->assertDontSee('NEW-0042')->assertDontSee('100987654')->assertDontSee('100111222');

        // Before employer-scoped withdrawals, a null evidence revision withdrew the immediately preceding revision.
        $this->withTenantExecutionContext($scope['tenant_id'], function () use ($scope, $first, $actor): void {
            PayrollApitCertificateEvidenceRevision::query()->create($scope + [
                'employee_id' => $first->employee_id, 'reviewed_by' => $actor, 'assessment_start' => '2026-04-01',
                'row_version' => 4, 'evidence' => null, 'withdrawal_reason' => 'Legacy successor withdrawal',
            ]);
        });
        $this->getJson($secondPath.$query)->assertOk()->assertJsonPath('data.employment_evidence.row_version', 4)
            ->assertJsonPath('data.employment_evidence.pay_sheet_serial', null);
        $this->getJson($firstPath.$query)->assertOk()->assertJsonPath('data.employment_evidence.row_version', 2);
        $this->postJson($firstPath.'/evidence/withdraw', $scope + ['expected_version' => 4, 'reason' => 'Wrong employer revision'])->assertConflict();
        $this->postJson($firstPath.'/evidence/withdraw', $scope + ['expected_version' => 2, 'reason' => 'Withdraw original declaration'])->assertOk()
            ->assertJsonPath('data.row_version', 5)->assertJsonPath('data.pay_sheet_serial', null);
        $this->postJson($firstPath.'/evidence/withdraw', $scope + ['expected_version' => 5, 'reason' => 'Duplicate withdrawal'])->assertConflict();
        $this->putJson($secondPath.'/evidence', array_replace($replacement, ['expected_version' => 4]))
            ->assertOk()->assertJsonPath('data.row_version', 6);
        $this->getJson($firstPath.$query)->assertOk()->assertJsonPath('data.employment_evidence.row_version', 5)
            ->assertJsonPath('data.employment_evidence.withdrawal_reason', 'Withdraw original declaration');
        $this->getJson($secondPath.'/evidence/history'.$query)->assertOk()->assertJsonPath('total', 6)
            ->assertJsonPath('data.0.employer_tin_ending', '1222')->assertJsonPath('data.1.employer_tin_ending', '7654')
            ->assertJsonPath('data.1.withdrawal_reason', 'Withdraw original declaration')
            ->assertJsonPath('data.2.employer_tin_ending', '1222')->assertJsonPath('data.2.withdrawal_reason', 'Legacy successor withdrawal');
        $this->getJson($secondPath.'/evidence/history'.$query.'&per_page=1&page=3')->assertOk()->assertJsonPath('total', 6)
            ->assertJsonPath('data.0.row_version', 4)->assertJsonPath('data.0.employer_tin_ending', '1222');
    }

    public function test_posted_employer_survives_profile_changes_and_groups_only_verified_accessible_payroll(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        $original = ['legal_name' => 'Original Payroll Company', 'tin' => '011111111', 'address_line_1' => 'Original address'];
        [$scope, $other, $actor, $run] = $this->financeFixture(employerProfile: $original);
        $tenant = $scope['tenant_id'];
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00', 'UTC'));
        [$anchor, $remote, $hidden, $backdated] = $this->withTenantExecutionContext($tenant, function () use ($scope, $other, $actor, $run, $tenant, $original): array {
            $anchor = $run->payslips()->whereRelation('employee', 'employee_number', 'EMPLOYEE')->with('employee')->sole();
            $snapshot = $run->employerRevisions()->sole();
            self::assertSame('2026-12-18', $snapshot->observed_on->toDateString());
            self::assertStringNotContainsString($original['tin'], $snapshot->getRawOriginal('employer'));
            $employee = $anchor->employee;
            $this->provideSharedPayrollPostingProfile($scope);
            $private = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'code' => 'PRIVATE', 'name' => 'Private workspace']);
            $otherScope = array_replace($scope, ['organization_unit_id' => $other]);
            $privateScope = array_replace($scope, ['organization_unit_id' => $private]);
            OrganizationUnitLegalProfileModel::query()->updateOrCreate($otherScope, $original);
            OrganizationUnitLegalProfileModel::query()->updateOrCreate($privateScope, $original);
            $assignment = PayrollEmployeeSalaryAssignment::query()->forTenant($tenant, $scope['organization_unit_id'])
                ->whereBelongsTo($employee, 'employee')->sole();
            foreach ([$otherScope, $privateScope] as $destination) {
                $structure = PayrollSalaryStructure::query()->create($destination + [
                    'code' => 'BRANCH-'.$destination['organization_unit_id'], 'name' => 'Branch payroll', 'cycle_type' => PayrollCycleType::Monthly, 'is_active' => true,
                ]);
                $assignment->replicate()->fill([
                    'organization_unit_id' => $destination['organization_unit_id'], 'salary_structure_id' => $structure->id,
                ])->save();
            }
            $employee->update(['organization_unit_id' => $other]);
            $remote = $this->postEmployerTestSupplement($otherScope, $employee->id, $actor, '2026-12-20', '125');
            $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00:00', 'UTC'));
            $employee->update(['organization_unit_id' => $private]);
            $hidden = $this->postEmployerTestSupplement($privateScope, $employee->id, $actor, '2026-12-21', '999');

            $employee->update(['organization_unit_id' => $scope['organization_unit_id']]);
            OrganizationUnitLegalProfileModel::query()->where('organization_unit_id', $scope['organization_unit_id'])->sole()
                ->update(['legal_name' => 'New Payroll Company', 'tin' => '022222222']);
            $backdated = $this->postEmployerTestSupplement($scope, $employee->id, $actor, '2026-12-19', '80');

            return [$anchor, $remote, $hidden, $backdated];
        });

        $token = $this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $this->withToken($token);
        $path = '/api/v1/payroll/payslips/'.$anchor->id.'/apit-certificate-review';
        $backdatedPath = '/api/v1/payroll/payslips/'.$backdated->id.'/apit-certificate-review';
        $query = '?'.http_build_query($scope);
        $this->getJson($path.$query)->assertOk()
            ->assertJsonPath('data.employer_name', $original['legal_name'])->assertJsonPath('data.employer_tin_ending', '1111')
            ->assertJsonPath('data.employer_evidence.source', 'posting')->assertJsonPath('data.employer_confirmed', true)
            ->assertJsonPath('data.includes_other_workspaces', true)->assertJsonPath('data.payslips.total', 3)
            ->assertJsonPath('data.payslips.data.1.payslip_id', null)->assertJsonPath('data.payslips.data.1.other_workspace', true)
            ->assertJsonPath('data.payslips.data.2.employer_scope', 'unverified')->assertJsonPath('data.payslips.data.2.included_in_totals', false)
            ->assertJsonPath('data.totals.taxable_cash', '1125.000000')->assertDontSee($hidden->payslip_number)->assertDontSee($original['tin']);
        $this->getJson('/api/v1/payroll/payslips/'.$remote->id.'/apit-certificate-review'.$query)->assertNotFound();
        $this->getJson($backdatedPath.$query)->assertOk()->assertJsonPath('data.employer_confirmed', false)
            ->assertJsonPath('data.employer_evidence.payout_date', '2026-12-19')->assertJsonPath('data.employer_evidence.observed_on', '2026-12-21');
        $annual = '/api/v1/payroll/payslips/'.$anchor->id.'/apit-annual-review';
        $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.employer_name', $original['legal_name'])
            ->assertJsonPath('data.coverage.confirmed_payroll_outside_access', true)->assertJsonPath('data.coverage.unverified_visible_payments', 1)
            ->assertJsonPath('data.employees.data.0.payment_count', 2)->assertJsonPath('data.employees.data.0.amounts.taxable_cash', '1125.000000')
            ->assertDontSee($hidden->payslip_number)->assertDontSee('Private workspace')->assertDontSee($original['tin']);
        $this->getJson('/api/v1/payroll/payslips/'.$backdated->id.'/apit-annual-review'.$query)->assertUnprocessable();
        $this->getJson('/api/v1/payroll/payslips/'.$hidden->id.'/apit-annual-review'.$query)->assertNotFound();
        $this->getJson($annual.'/worksheet'.$query.'&schedule=01&reconciled=1')->assertUnprocessable()
            ->assertJsonPath('message', 'Resolve the annual review’s payroll coverage checks before downloading a worksheet.')
            ->assertDontSee($hidden->payslip_number)->assertDontSee('Private workspace');
        $this->getJson('/api/v1/payroll/payslips/'.$hidden->id.'/apit-annual-review/worksheet'.$query.'&schedule=03&reconciled=1')->assertNotFound();

        $proof = $scope + [
            'expected_version' => 1, 'legal_name' => 'New Payroll Company', 'tin' => '022222222',
            'address' => 'New address', 'evidence_reference' => 'Payroll remittance voucher A', 'reviewed' => true,
        ];
        $this->putJson($backdatedPath.'/employer', array_replace($proof, ['organization_unit_id' => $other]))->assertNotFound();
        $this->putJson($backdatedPath.'/employer', $proof)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.row_version', 2)->assertJsonPath('data.source', 'reviewed')->assertDontSee($proof['tin']);
        $this->putJson($backdatedPath.'/employer', $proof)->assertConflict();
        $this->getJson($path.$query)->assertOk()->assertJsonPath('data.totals.taxable_cash', '1125.000000')
            ->assertJsonPath('data.payslips.data.2.employer_scope', 'different');
        $this->getJson($backdatedPath.$query)->assertOk()->assertJsonPath('data.totals.taxable_cash', '80.000000')
            ->assertJsonPath('data.includes_other_workspaces', false);
        $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.coverage.unverified_visible_payments', 0)
            ->assertJsonPath('data.employees.data.0.amounts.taxable_cash', '1125.000000');

        $this->putJson($backdatedPath.'/employer', array_replace($proof, [
            'expected_version' => 2, 'tin' => $original['tin'], 'legal_name' => $original['legal_name'],
            'address' => $original['address_line_1'], 'evidence_reference' => 'Corrected payer confirmation B',
        ]))->assertOk()->assertJsonPath('data.row_version', 3);
        $this->getJson($path.$query)->assertOk()->assertJsonPath('data.totals.taxable_cash', '1205.000000')
            ->assertJsonPath('data.payslips.data.2.included_in_totals', true);
        $this->getJson($backdatedPath.'/employer/history'.$query)->assertOk()->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.tin_ending', '1111')->assertJsonPath('data.1.tin_ending', '2222')
            ->assertJsonPath('data.2.source', 'posting')->assertDontSee($original['tin'])->assertDontSee($proof['tin']);
        $this->postJson($path.'/issuance/prepare', $scope + [
            'service_from' => '2026-12-01', 'service_through' => '2026-12-21', 'signed_on' => '2026-12-21',
            'cessation_date' => '2026-12-21', 'cessation_reference' => 'Verified employer departure',
            'form_reference' => 'Prescribed form reference',
        ])->assertUnprocessable()->assertJsonValidationErrors('coverage')->assertDontSee($hidden->payslip_number);
    }

    public function test_annual_apit_review_groups_paid_regular_payroll_and_flags_filing_evidence(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        [$scope, , $actor, $run] = $this->financeFixture(employerProfile: [
            'legal_name' => 'Annual Review Employer', 'tin' => '100987654', 'address_line_1' => 'Annual employer address',
        ], includeTaxFreeEmployee: true);
        $tenant = $scope['tenant_id'];
        $this->travelTo(CarbonImmutable::parse('2026-12-19 12:00:00', 'UTC'));
        [$slips, $supplement] = $this->withTenantExecutionContext($tenant, function () use ($scope, $actor, $run): array {
            $slips = $run->payslips()->with('employee')->get()->keyBy(fn (PayrollPayslip $slip): string => $slip->employee->employee_number);

            return [$slips, $this->postEmployerTestSupplement($scope, $slips['EMPLOYEE']->employee_id, $actor, '2026-12-19', '50', '5')];
        });
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token'));
        $query = '?'.http_build_query($scope);
        $annual = '/api/v1/payroll/payslips/'.$slips['EMPLOYEE']->id.'/apit-annual-review';
        $this->getJson($annual.$query)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.assessment_start', '2026-04-01')->assertJsonPath('data.assessment_end', '2027-03-31')
            ->assertJsonPath('data.totals.unclassified', '205.000000')->assertJsonPath('data.schedule_counts.review', 1);

        $primary = ['from' => '2026-12-01', 'through' => '2026-12-18', 'classification' => 'primary', 'evidence_reference' => 'Reviewed primary declaration'];
        $secondary = ['from' => '2026-12-19', 'through' => '2027-03-31', 'classification' => 'secondary', 'evidence_reference' => 'Reviewed secondary declaration'];
        foreach (['EMPLOYEE' => ['0001', '901234567V'], 'EMPLOYER' => ['0001', '901234567V'], 'LOW' => ['0002', '920123456V']] as $name => [$serial, $nic]) {
            $slip = $slips[$name];
            $review = '/api/v1/payroll/payslips/'.$slip->id.'/apit-certificate-review';
            $token = $this->getJson($review.$query)->assertOk()->json('data.employer_token');
            $this->putJson($review.'/evidence', $scope + [
                'expected_version' => 0, 'employer_token' => $token, 'pay_sheet_serial' => $serial,
                'reviewed' => true, 'periods' => $name === 'EMPLOYEE' ? [$primary, $secondary] : [$primary],
            ])->assertOk();
            $identity = $name === 'EMPLOYER' ? ['tin' => '012345678'] : ['tin_not_required_year' => 2026, 'tin_not_required_reference' => 'Reviewed registration evidence'];
            $this->putJson('/api/v1/hr/employees/'.$slip->employee_id.'/tax-identity', $scope + $identity + [
                'expected_version' => 0, 'legal_name' => 'Reviewed '.$name, 'identity_type' => 'nic', 'identity_number' => $nic,
                'evidence_reference' => 'Verified identity', 'reviewed' => true,
            ])->assertOk();
        }

        $report = $this->getJson($annual.$query.'&per_page=1')->assertOk()->assertJsonPath('data.employees.total', 3)
            ->assertJsonPath('data.totals.gross_taxable_remuneration', '3150.000000')
            ->assertJsonPath('data.totals.primary', '200.000000')->assertJsonPath('data.totals.secondary', '5.000000')
            ->assertJsonPath('data.totals.unclassified', '0.000000')->assertJsonPath('data.schedule_counts.schedule_01', 2)
            ->assertJsonPath('data.schedule_counts.schedule_03_candidate', 1)->assertJsonPath('data.employees.data.0.schedule', 'schedule_01')
            ->assertJsonPath('data.employees.data.0.tax.secondary', '5.000000')->assertJsonPath('data.employees.data.0.payment_count', 2)
            ->assertDontSee('901234567V')->assertDontSee('012345678')->assertDontSee('100987654')->assertDontSee('0001');
        $checks = $report->json('data.employees.data.0.checks');
        self::assertContains('employee_tin', $checks);
        self::assertContains('duplicate_serial', $checks);
        self::assertContains('duplicate_identity', $checks);
        $this->getJson($annual.$query.'&per_page=1&page=2')->assertOk()->assertJsonPath('data.employees.data.0.employee_number', 'EMPLOYER')
            ->assertJsonPath('data.employees.data.0.amounts.tax_on_tax', '100.000000')
            ->assertJsonPath('data.employees.data.0.tax.primary', '100.000000');
        $this->getJson($annual.$query.'&per_page=1&page=3')->assertOk()->assertJsonPath('data.employees.data.0.schedule', 'schedule_03_candidate')
            ->assertJsonPath('data.employees.data.0.checks', ['filing_particulars']);

        $worksheet = $annual.'/worksheet'.$query;
        $schedule01 = $worksheet.'&schedule=01&reconciled=1';
        $schedule03 = $worksheet.'&schedule=03&reconciled=1';
        $this->getJson($worksheet.'&schedule=01')->assertUnprocessable()->assertJsonValidationErrors('reconciled');
        $this->getJson($worksheet.'&schedule=02&reconciled=1')->assertUnprocessable()->assertJsonValidationErrors('schedule');
        $this->getJson($schedule01)->assertUnprocessable()->assertDontSee('901234567V');
        $this->getJson($schedule03)->assertUnprocessable();

        $address = '22 Sample Lane Colombo';
        foreach (['EMPLOYEE' => '0001', 'EMPLOYER' => '0003', 'LOW' => '0002'] as $name => $serial) {
            $slip = $slips[$name];
            $identityPath = '/api/v1/hr/employees/'.$slip->employee_id.'/tax-identity';
            if ($name !== 'LOW') {
                $this->putJson($identityPath, $scope + [
                    'expected_version' => 1, 'legal_name' => 'Reviewed '.$name, 'tin' => $name === 'EMPLOYEE' ? '001234567' : '012345678',
                    'identity_type' => $name === 'EMPLOYEE' ? 'nic' : 'passport', 'identity_number' => $name === 'EMPLOYEE' ? '901234567V' : 'B1005678',
                    'evidence_reference' => 'Verified identity', 'reviewed' => true,
                ])->assertOk();
            }
            $review = '/api/v1/payroll/payslips/'.$slip->id.'/apit-certificate-review';
            $token = $this->getJson($review.$query)->assertOk()->json('data.employer_token');
            $revision = $scope + [
                'expected_version' => 1, 'employer_token' => $token, 'pay_sheet_serial' => $serial,
                'reviewed' => true, 'periods' => $name === 'EMPLOYEE' ? [$primary, $secondary] : [$primary],
            ];
            $filing = [
                'name_with_initials' => 'R. '.$name, 'designation' => 'Analyst', 'employment_from' => '2026-04-01',
                'employment_through' => '2027-03-31', 'evidence_reference' => 'Reviewed employer service',
                'expected_identity_version' => $name === 'LOW' ? 1 : 2,
            ];
            if ($name === 'EMPLOYEE') {
                $this->putJson($review.'/evidence', $revision + ['filing' => array_replace($filing, ['expected_identity_version' => 1])])
                    ->assertConflict()->assertDontSee('001234567');
            }
            if ($name === 'LOW') {
                $this->putJson($review.'/evidence', $revision + ['filing' => []])->assertUnprocessable()->assertJsonValidationErrors('filing');
                $this->putJson($review.'/evidence', $revision + ['filing' => array_replace($filing, ['name_with_initials' => '＝1+1'])])
                    ->assertUnprocessable()->assertJsonValidationErrors('filing.name_with_initials');
                $this->putJson($review.'/evidence', $revision + ['filing' => $filing + ['address' => '22, Sample Lane']])
                    ->assertUnprocessable()->assertJsonValidationErrors('filing.address');
                $this->putJson($review.'/evidence', $revision + ['filing' => $filing])->assertOk();
                $this->getJson($annual.$query.'&per_page=1&page=3')->assertOk()
                    ->assertJsonPath('data.employees.data.0.checks', ['filing_address', 'filing_threshold']);
                $this->getJson($schedule03)->assertUnprocessable();
                $revision['expected_version'] = 2;
                $filing += ['address' => $address, 'below_threshold_confirmed' => true];
            }
            $this->putJson($review.'/evidence', $revision + ['filing' => $filing])->assertOk()->assertDontSee($address);
            $this->getJson($review.$query)->assertOk()->assertJsonPath('data.employment_evidence.filing.has_address', $name === 'LOW')
                ->assertJsonMissingPath('data.employment_evidence.filing.identity_revision_id')->assertDontSee($address);
            if ($name === 'LOW') {
                $revision['expected_version'] = 3;
                $this->putJson($review.'/evidence', $revision)->assertOk();
                $this->getJson($review.'/evidence/history'.$query)->assertOk()->assertJsonPath('data.0.filing.has_address', true)->assertDontSee($address);
            }
        }
        $this->withTenantExecutionContext($tenant, function () use ($slips, $supplement, $scope): void {
            foreach ([$slips['EMPLOYEE'], $supplement] as $paid) {
                $paid->assessmentYearWithholding()->create([
                    'tenant_id' => $scope['tenant_id'], 'payer_workspace_id' => $scope['organization_unit_id'], 'year_start' => '2026-04-01',
                    'opening_through' => '2026-11-30', 'opening_taxable_pay' => '8200', 'opening_withheld' => '32',
                    'opening_reference' => 'Internal reference for earlier withholding', 'cumulative_taxable_pay' => '9200',
                    'withheld_before' => '32', 'tax_due' => '132',
                ]);
            }
        });
        $review = '/api/v1/payroll/payslips/'.$slips['EMPLOYEE']->id.'/apit-certificate-review';
        $employerToken = $this->getJson($review.$query)->assertOk()->assertJsonPath('data.requires_external_payroll', true)
            ->assertJsonPath('data.opening_balance.through', '2026-11-30')->assertJsonPath('data.opening_balance.taxable_pay', '8200.000000')
            ->assertJsonPath('data.opening_balance.prior_employer_reviewed', false)->assertJsonPath('data.payslips.data.1.opening_needs_review', true)
            ->assertDontSee('Internal reference for earlier withholding')->json('data.employer_token');
        $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.employees.data.0.checks', ['external_payroll']);
        $this->getJson($schedule01)->assertUnprocessable();
        $proof = ['prior_employer_tin' => '299988877', 'evidence_reference' => 'Prior employer T-10 for 2026/2027', 'expected_identity_version' => 2];
        $revision = $scope + ['expected_version' => 2, 'employer_token' => $employerToken, 'pay_sheet_serial' => '0001',
            'reviewed' => true, 'periods' => [$primary, $secondary]];
        $this->putJson($review.'/evidence', $revision + ['opening_review' => array_replace($proof, ['prior_employer_tin' => '100987654'])])
            ->assertUnprocessable()->assertJsonValidationErrors('opening_review.prior_employer_tin');
        $this->putJson($review.'/evidence', $revision + ['opening_review' => array_replace($proof, ['expected_identity_version' => 1])])->assertConflict();
        $this->putJson($review.'/evidence', $revision + ['opening_review' => $proof])->assertOk()->assertJsonPath('data.row_version', 3)
            ->assertJsonPath('data.opening_review.prior_employer_tin_ending', '8877')->assertDontSee('299988877')
            ->assertDontSee('Internal reference for earlier withholding');
        $this->getJson($review.$query)->assertOk()->assertJsonPath('data.requires_external_payroll', false)
            ->assertJsonPath('data.opening_balance.prior_employer_reviewed', true)->assertJsonPath('data.payslips.data.1.opening_needs_review', false);
        $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.worksheets_supported', true)
            ->assertJsonPath('data.employees.data.0.checks', [])->assertJsonPath('data.employees.data.2.checks', [])
            ->assertDontSee($address)->assertDontSee('001234567')->assertDontSee('B1005678');
        $csv01 = $this->getJson($schedule01)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertDownload('schedule-01-2026-2027-worksheet.csv')->streamedContent();
        $csv03 = $this->getJson($schedule03)->assertOk()->assertDownload('schedule-03-2026-2027-worksheet.csv')->streamedContent();
        $rows = fn (string $csv): array => array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\r\n", trim($csv)));
        [$header01, $employee01, $employer01] = $rows($csv01);
        self::assertSame(['Tax deducted under Primary Employment', 'Tax deducted under Secondary Employment', 'Total Tax Deducted', 'Employee NIC', 'Employee Passport No.', 'Employee TIN'], array_slice($header01, 9));
        self::assertSame(['0001', 'R. EMPLOYEE', 'Analyst', '04/01/2026', '03/31/2027'], array_slice($employee01, 0, 5));
        self::assertSame(['1050.00', '0.00', '1050.00'], array_slice($employee01, 5, 3));
        self::assertSame(['100.00', '5.00', '105.00', '901234567V', '', '001234567'], array_slice($employee01, 9));
        self::assertSame(['100.00', '1100.00'], array_slice($employer01, 6, 2));
        self::assertSame(['100.00', '0.00', '100.00', '', 'B1005678', '012345678'], array_slice($employer01, 9));
        [$header03, $employee03] = $rows($csv03);
        self::assertSame(['Primary Employment / Secondary Employment', 'Employee Address', 'Employee NIC', 'Employee Passport No.', 'Employee TIN'], array_slice($header03, 9));
        self::assertSame(['Primary Employment', $address, '920123456V', '', ''], array_slice($employee03, 9));
        self::assertStringNotContainsString($address, $csv01);
        self::assertStringNotContainsString('299988877', $csv01);
        $this->getJson($annual.'/statement'.$query)->assertOk()
            ->assertJsonPath('data.unresolved_employees', 0)->assertJsonPath('data.mixed_employment_employees', 1)
            ->assertJsonPath('data.annual.C.employee_count', 0)->assertJsonPath('data.primary_bands', null);
        $this->getJson($annual.'/statement/worksheet'.$query.'&reconciled=1')->assertUnprocessable();
        $this->getJson($review.'/evidence/history'.$query)->assertOk()->assertJsonPath('data.0.opening_review.prior_employer_tin_ending', '8877')
            ->assertDontSee('299988877')->assertDontSee('Internal reference for earlier withholding');

        $register = [
            'evidence_reference' => 'Reviewed earlier payroll register', 'expected_identity_version' => 2,
            'payments' => [
                ['payout_date' => '2026-10-31', 'taxable_cash' => '3200.000001', 'taxable_non_cash' => '0', 'tax_on_tax' => '0',
                    'excluded_benefits' => '15', 'employee_withholding' => '10'],
                ['payout_date' => '2026-11-30', 'taxable_cash' => '4699.999999', 'taxable_non_cash' => '295', 'tax_on_tax' => '5',
                    'excluded_benefits' => '20', 'employee_withholding' => '17'],
            ],
        ];
        $revision['expected_version'] = 3;
        $this->putJson($review.'/evidence', $revision + ['opening_review' => $register])
            ->assertUnprocessable()->assertJsonValidationErrors('opening_review.payments.0.payout_date');
        $revision['periods'] = [
            array_replace($primary, ['from' => '2026-10-01', 'through' => '2026-10-31']),
            array_replace($secondary, ['from' => '2026-11-01', 'through' => '2026-11-30']),
            $primary,
            $secondary,
        ];
        $wrong = $register;
        $wrong['payments'][1]['employee_withholding'] = '16';
        $this->putJson($review.'/evidence', $revision + ['opening_review' => $wrong])
            ->assertUnprocessable()->assertJsonValidationErrors('opening_review.payments');
        $wrong = $register;
        $wrong['payments'][1]['payout_date'] = '2026-10-31';
        $this->putJson($review.'/evidence', $revision + ['opening_review' => $wrong])
            ->assertUnprocessable()->assertJsonValidationErrors('opening_review.payments.1.payout_date');
        $this->putJson($review.'/evidence', $revision + ['opening_review' => $register + ['prior_employer_tin' => '299988877']])
            ->assertUnprocessable()->assertJsonValidationErrors('opening_review.prior_employer_tin');
        $this->putJson($review.'/evidence', $revision + ['opening_review' => $register])->assertOk()->assertJsonPath('data.row_version', 4)
            ->assertJsonPath('data.opening_review.external_payment_count', 2)->assertJsonPath('data.opening_review.prior_employer_tin_ending', null)
            ->assertJsonMissingPath('data.opening_review.payments');
        $this->getJson($review.$query)->assertOk()->assertJsonPath('data.opening_balance.external_payroll_reviewed', true)
            ->assertJsonPath('data.opening_balance.external_payroll.payments.0.taxable_cash', '3200.000001')
            ->assertJsonPath('data.opening_balance.external_payroll.payments.1.employee_withholding', '17.000000')
            ->assertJsonPath('data.requires_external_payroll', true);
        $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.employees.data.0.checks', [])
            ->assertJsonPath('data.employees.data.0.external_payment_count', 2)
            ->assertJsonPath('data.totals.gross_taxable_remuneration', '11350.000000')
            ->assertJsonPath('data.totals.primary', '210.000000')->assertJsonPath('data.totals.secondary', '27.000000')
            ->assertDontSee('Reviewed earlier payroll register');
        [, $externalEmployee] = $rows($this->getJson($schedule01)->assertOk()->streamedContent());
        self::assertSame(['8950.00', '300.00', '9250.00', '35.00', '110.00', '27.00', '137.00'], array_slice($externalEmployee, 5, 7));
        $this->getJson($schedule03)->assertOk();
        $this->putJson($review.'/evidence', array_replace($revision, ['expected_version' => 4, 'periods' => [$primary, $secondary]]))->assertOk();
        $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.employees.data.0.checks', ['external_payroll'])
            ->assertJsonPath('data.employees.data.0.external_payment_count', 0);
        $this->getJson($schedule01)->assertUnprocessable();
        $this->putJson($review.'/evidence', array_replace($revision, ['expected_version' => 5]))->assertOk();
        $this->getJson($schedule01)->assertOk();

        $this->putJson('/api/v1/hr/employees/'.$slips['LOW']->employee_id.'/tax-identity', $scope + [
            'expected_version' => 1, 'legal_name' => 'Updated low payroll identity', 'identity_type' => 'nic', 'identity_number' => '920123456V',
            'tin_not_required_year' => 2026, 'tin_not_required_reference' => 'Reviewed registration evidence',
            'evidence_reference' => 'Updated review', 'reviewed' => true,
        ])->assertOk();
        $this->getJson($schedule03)->assertUnprocessable()->assertDontSee($address);
        $this->getJson($annual.$query.'&per_page=1&page=3')->assertOk()->assertJsonPath('data.employees.data.0.checks', ['filing_particulars']);

        $this->putJson('/api/v1/hr/employees/'.$slips['EMPLOYEE']->employee_id.'/tax-identity', $scope + [
            'expected_version' => 2, 'legal_name' => 'Updated employee identity', 'identity_type' => 'nic', 'identity_number' => '901234567V',
            'tin' => '001234567', 'evidence_reference' => 'Updated review', 'reviewed' => true,
        ])->assertOk();
        $this->getJson($review.$query)->assertOk()->assertJsonPath('data.requires_external_payroll', true)
            ->assertJsonPath('data.opening_balance.external_payroll_reviewed', false);
        $this->getJson($schedule01)->assertUnprocessable()->assertDontSee('299988877');

        $this->withTenantExecutionContext($tenant, fn () => app(PayRunExecutionService::class)->reversePayRun($supplement->pay_run_id, $actor, 'Correct supplemental pay'));
        $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.totals.secondary', '0.000000')
            ->assertJsonPath('data.employees.data.0.payment_count', 1);
    }

    public function test_schedule03_checks_secondary_and_prior_employer_threshold_reviews_against_payroll(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        [$scope, , $actor, $run] = $this->financeFixture(employerProfile: [
            'legal_name' => 'Annual Review Employer', 'tin' => '100987654', 'address_line_1' => 'Annual employer address',
        ], includeTaxFreeEmployee: true);
        $tenant = $scope['tenant_id'];
        $slips = $this->withTenantExecutionContext($tenant, fn () => $run->payslips()->with('employee')->get()
            ->keyBy(fn (PayrollPayslip $slip): string => $slip->employee->employee_number));
        $login = fn (): string => $this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $this->withToken($login());
        $query = '?'.http_build_query($scope);
        $period = ['from' => '2026-04-01', 'through' => '2027-03-31', 'classification' => 'primary', 'evidence_reference' => 'Reviewed employment declaration'];
        $low = $slips['LOW'];
        $path = '/api/v1/payroll/payslips/'.$low->id;
        $review = $path.'/apit-certificate-review';
        $annual = $path.'/apit-annual-review';
        $worksheet = $annual.'/worksheet'.$query.'&schedule=03&reconciled=1';
        foreach (['EMPLOYEE' => '1001', 'EMPLOYER' => '1002', 'LOW' => '1003'] as $number => $serial) {
            $payout = '/api/v1/payroll/payslips/'.$slips[$number]->id.'/apit-certificate-review';
            $this->putJson($payout.'/evidence', $scope + [
                'expected_version' => 0, 'employer_token' => $this->getJson($payout.$query)->assertOk()->json('data.employer_token'),
                'pay_sheet_serial' => $serial, 'reviewed' => true,
                'periods' => [$number === 'LOW' ? array_replace($period, ['classification' => 'secondary']) : $period],
            ])->assertOk();
        }
        $this->putJson('/api/v1/hr/employees/'.$low->employee_id.'/tax-identity', $scope + [
            'expected_version' => 0, 'legal_name' => 'Reviewed payroll employee', 'identity_type' => 'nic', 'identity_number' => '920123456V',
            'tin_not_required_year' => 2026, 'tin_not_required_reference' => 'Reviewed registration basis',
            'evidence_reference' => 'Verified employee identity', 'reviewed' => true,
        ])->assertOk();
        $report = fn () => $this->getJson($annual.$query.'&per_page=1&page=3')->assertOk();
        $report()->assertJsonPath('data.employees.data.0.checks', ['filing_threshold_basis'])
            ->assertJsonPath('data.employees.data.0.schedule_03_context.employer_peak', '1000.000000');
        $this->getJson($worksheet)->assertUnprocessable();
        $revision = $scope + [
            'expected_version' => 1, 'employer_token' => $this->getJson($review.$query)->assertOk()->json('data.employer_token'),
            'pay_sheet_serial' => '1003', 'reviewed' => true, 'periods' => [array_replace($period, ['classification' => 'secondary'])],
        ];
        $filing = [
            'name_with_initials' => 'R. Employee', 'designation' => 'Analyst', 'employment_from' => '2026-04-01', 'employment_through' => '2027-03-31',
            'evidence_reference' => 'Employer service evidence', 'expected_identity_version' => 1, 'below_threshold_confirmed' => true,
            'address' => '22 Sample Lane',
        ];
        $monthly = [
            'basis' => 'combined_monthly', 'employer_gross' => '1000', 'employer_peak' => '1000', 'payout_through' => '2026-12-18',
            'reviewed_gross' => '149999.999999', 'evidence_reference' => 'Reviewed resident secondary declaration and primary pay',
        ];
        $this->putJson($review.'/evidence', $revision + ['filing' => $filing + ['threshold_review' => array_replace($monthly, ['reviewed_gross' => '150000'])]])
            ->assertOk();
        $this->getJson($worksheet)->assertUnprocessable();
        $revision['expected_version'] = 2;
        $this->putJson($review.'/evidence', $revision + ['filing' => $filing + ['threshold_review' => $monthly]])->assertOk();
        $report()->assertJsonPath('data.employees.data.0.schedule', 'schedule_03_candidate')->assertJsonPath('data.employees.data.0.checks', [])
            ->assertDontSee('Reviewed resident secondary declaration');
        self::assertStringContainsString('Secondary Employment', $this->getJson($worksheet)->assertOk()->streamedContent());

        $this->travelTo(CarbonImmutable::parse('2026-12-19 12:00:00', 'UTC'));
        $supplement = $this->withTenantExecutionContext($tenant, function () use ($scope, $actor, $low): PayrollPayslip {
            $payment = $this->postEmployerTestSupplement($scope, $low->employee_id, $actor, '2026-12-19', '150000');
            $payment->assessmentYearWithholding()->create([
                'tenant_id' => $scope['tenant_id'], 'payer_workspace_id' => $scope['organization_unit_id'], 'year_start' => '2026-04-01',
                'opening_through' => '2026-11-30', 'opening_taxable_pay' => '250000', 'opening_withheld' => '0',
                'opening_reference' => 'Prior employment Table 05 balance', 'cumulative_taxable_pay' => '401000',
                'withheld_before' => '0', 'tax_due' => '0',
            ]);

            return $payment;
        });
        $this->withToken($login());
        $this->getJson($worksheet)->assertUnprocessable();
        $revision['expected_version'] = 3;
        $revision['periods'] = [$period];
        $revision['opening_review'] = ['prior_employer_tin' => '299988877', 'evidence_reference' => 'Reviewed prior employer T-10', 'expected_identity_version' => 1];
        $supplementReview = '/api/v1/payroll/payslips/'.$supplement->id.'/apit-certificate-review/evidence';
        $annualBasis = [
            'basis' => 'annual', 'employer_gross' => '151000', 'payout_through' => '2026-12-19',
            'reviewed_gross' => '400999.99', 'evidence_reference' => 'Verified cumulative annual payroll and T-10',
        ];
        $this->putJson($supplementReview, $revision + ['filing' => $filing + ['threshold_review' => $annualBasis]])->assertOk();
        $report()->assertJsonPath('data.employees.data.0.checks', ['filing_threshold_basis']);
        $this->getJson($worksheet)->assertUnprocessable();
        $revision['expected_version'] = 4;
        $annualBasis['reviewed_gross'] = '410000';
        $this->putJson($supplementReview, $revision + ['filing' => $filing + ['threshold_review' => $annualBasis]])->assertOk();
        $report()->assertJsonPath('data.employees.data.0.schedule', 'schedule_03_candidate')
            ->assertJsonPath('data.employees.data.0.amounts.gross_taxable_remuneration', '151000.000000');
        $csv = $this->getJson($worksheet)->assertOk()->streamedContent();
        self::assertStringContainsString('Primary Employment', $csv);
        self::assertStringContainsString('151000.00', $csv);
        self::assertStringNotContainsString('250000.00', $csv);
        $this->withTenantExecutionContext($tenant, fn () => app(PayRunExecutionService::class)->reversePayRun($supplement->pay_run_id, $actor, 'Correct threshold example'));
        $this->getJson($worksheet)->assertUnprocessable();
    }

    public function test_annual_apit_reviews_external_payroll_without_an_opening_or_employee_payslip(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        [$scope, $other, , $run] = $this->financeFixture(employerProfile: [
            'legal_name' => 'Annual External Employer', 'tin' => '100987654', 'address_line_1' => 'Annual employer address',
        ]);
        $tenant = $scope['tenant_id'];
        [$slips, $former, $otherEmployee] = $this->withTenantExecutionContext($tenant, function () use ($scope, $other, $run): array {
            $employees = [];
            foreach ([$scope['organization_unit_id'] => 'EXTERNAL-FORMER', $other => 'EXTERNAL-OTHER'] as $workspace => $number) {
                $employees[] = app(EmployeeCreationService::class)->create(new CreateEmployeeData(
                    tenantId: $scope['tenant_id'], organizationUnitId: $workspace, employeeNumber: $number,
                    firstName: 'Former', displayName: 'Former Employee', joinedDate: '2026-04-01', resignedDate: '2026-06-30', status: EmployeeStatus::Terminated,
                ));
            }

            return [$run->payslips()->with('employee')->get()->keyBy(fn (PayrollPayslip $slip): string => $slip->employee->employee_number), ...$employees];
        });
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token'));
        $query = '?'.http_build_query($scope);
        $annual = '/api/v1/payroll/payslips/'.$slips['EMPLOYEE']->id.'/apit-annual-review';
        $directory = $annual.'/external-register';
        $edit = $directory.'/'.$former->id;
        $file = $annual.'/worksheet'.$query.'&schedule=03&reconciled=1';
        $this->getJson($directory.'/employees'.$query.'&search=EXTERNAL-FORMER')->assertOk()->assertJsonPath('data.0.id', $former->id);
        $this->getJson($directory.'/'.$otherEmployee->id.$query)->assertNotFound();
        $this->getJson($edit.$query)->assertOk()->assertJsonPath('data.employee_identity_version', null)->assertJsonPath('data.external_register', null);
        $period = ['from' => '2026-04-01', 'through' => '2027-03-31', 'classification' => 'primary', 'evidence_reference' => 'Verified declaration'];
        $base = $scope + ['employer_token' => $this->getJson($edit.$query)->assertOk()->json('data.employer_token'), 'reviewed' => true, 'periods' => [$period]];
        $identity = ['expected_version' => 0, 'legal_name' => 'Reviewed employee', 'identity_type' => 'nic',
            'identity_number' => '920123456V', 'evidence_reference' => 'Identity evidence', 'reviewed' => true];
        $register = ['expected_identity_version' => 1, 'evidence_reference' => 'External regular-pay register', 'payments' => [[
            'payout_date' => '2026-06-30', 'taxable_cash' => '40000', 'taxable_non_cash' => '150', 'tax_on_tax' => '0',
            'excluded_benefits' => '25', 'employee_withholding' => '0',
        ]]];
        $filing = [
            'name_with_initials' => 'R. Employee', 'designation' => 'Analyst', 'employment_from' => '2026-04-01', 'employment_through' => '2026-06-30',
            'evidence_reference' => 'Verified service', 'expected_identity_version' => 1, 'below_threshold_confirmed' => true, 'address' => '22 Sample Lane',
        ];
        $revision = $base + ['expected_version' => 0, 'pay_sheet_serial' => 'EXT-100', 'filing' => $filing, 'external_register' => $register];
        $this->putJson($edit, $revision)->assertConflict();
        $this->putJson('/api/v1/hr/employees/'.$former->id.'/tax-identity', $scope + $identity + [
            'tin_not_required_year' => 2026, 'tin_not_required_reference' => 'Verified registration review',
        ])->assertOk();
        $future = $register;
        $future['payments'][0]['payout_date'] = '2026-12-19';
        $this->putJson($edit, array_replace($revision, ['external_register' => $future]))
            ->assertUnprocessable()->assertJsonValidationErrors('external_register.payments.0.payout_date');
        $this->putJson($edit, $revision)->assertOk()->assertJsonPath('data.external_register.payment_count', 1)->assertDontSee('22 Sample Lane');
        $this->putJson($edit, $revision)->assertConflict();
        $this->getJson($edit.$query)->assertOk()->assertJsonPath('data.external_register_current', true)
            ->assertJsonPath('data.external_register.payments.0.taxable_cash', '40000.000000');
        foreach (['EMPLOYEE' => '1001', 'EMPLOYER' => '1002'] as $number => $serial) {
            $payout = '/api/v1/payroll/payslips/'.$slips[$number]->id.'/apit-certificate-review';
            $this->putJson($payout.'/evidence', $base + ['expected_version' => 0, 'pay_sheet_serial' => $serial])->assertOk();
        }
        $row = $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.employees.total', 3)
            ->assertDontSee('External regular-pay register')->assertDontSee('22 Sample Lane')->json('data.employees.data.2');
        self::assertSame('EXTERNAL-FORMER', $row['employee_number']);
        self::assertSame(0, $row['payment_count']);
        self::assertSame(1, $row['external_payment_count']);
        self::assertSame('40150.000000', $row['amounts']['gross_taxable_remuneration']);
        $csv = $this->getJson($file)->assertOk()->streamedContent();
        self::assertStringContainsString('EXT-100', $csv);
        self::assertStringContainsString('40150.00', $csv);

        $t10 = $scope + [
            'employee_id' => $former->id, 'service_from' => '2026-04-01', 'service_through' => '2026-06-30', 'signed_on' => '2026-12-18',
            'cessation_date' => '2026-06-30', 'cessation_reference' => 'Reviewed end of employment', 'form_reference' => 'Issued form review',
            'external' => [
                'employer_tin' => '100987654', 'pay_sheet_serial' => 'EXT-100', 'employment_classification' => 'primary',
                'reference' => 'External regular-pay register', 'reviewed' => true,
                'payout_from' => '2026-06-30', 'payout_through' => '2026-06-30',
                'amounts' => ['taxable_cash' => '39999', 'taxable_non_cash' => '150', 'tax_on_tax' => '0', 'excluded_benefits' => '25',
                    'employee_withholding' => '0', 'arrears_credit' => '0', 'remitted' => '0'],
            ],
        ];
        $this->postJson('/api/v1/payroll/apit-certificates/external/prepare', $t10)->assertUnprocessable()->assertJsonValidationErrors('coverage');
        $t10['external']['amounts']['taxable_cash'] = '40000';
        $this->postJson('/api/v1/payroll/apit-certificates/external/prepare', $t10)->assertOk()
            ->assertJsonPath('data.worksheet.amounts.gross_taxable_remuneration', '40150.000000');
        $this->putJson('/api/v1/hr/employees/'.$former->id.'/tax-identity', $scope + array_replace($identity, [
            'expected_version' => 1, 'legal_name' => 'Rechecked former employee',
        ]) + ['tin_not_required_year' => 2026, 'tin_not_required_reference' => 'Rechecked registration review'])->assertOk();
        $this->getJson($edit.$query)->assertOk()->assertJsonPath('data.external_register_current', false);
        $this->getJson($file)->assertUnprocessable();
        $this->postJson('/api/v1/payroll/apit-certificates/external/prepare', $t10)->assertUnprocessable()->assertJsonValidationErrors('coverage');
        $revision['expected_version'] = 1;
        $revision['filing']['expected_identity_version'] = 2;
        $revision['external_register']['expected_identity_version'] = 2;
        $this->putJson($edit, $revision)->assertOk();

        $paidReview = '/api/v1/payroll/payslips/'.$slips['EMPLOYEE']->id.'/apit-certificate-review';
        $this->putJson('/api/v1/hr/employees/'.$slips['EMPLOYEE']->employee_id.'/tax-identity',
            $scope + array_replace($identity, ['identity_number' => '900222333V']) + ['tin' => '012345678'])->assertOk();
        $duplicate = $register;
        $duplicate['payments'][0]['payout_date'] = '2026-12-18';
        $this->putJson($paidReview.'/evidence', $base + ['expected_version' => 1, 'pay_sheet_serial' => '1001', 'external_register' => $duplicate])
            ->assertOk();
        $this->getJson($paidReview.$query)->assertOk()->assertJsonPath('data.requires_external_payroll', true);
        self::assertContains('external_payroll_overlap', $this->getJson($annual.$query)->assertOk()->json('data.employees.data.0.checks'));
        $this->getJson($file)->assertUnprocessable();
        $this->putJson($paidReview.'/evidence', $base + ['expected_version' => 2, 'pay_sheet_serial' => '1001', 'external_register' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('external_register_removal_reason');
        $this->putJson($paidReview.'/evidence', $base + [
            'expected_version' => 2, 'pay_sheet_serial' => '1001', 'external_register' => null,
            'external_register_removal_reason' => 'Payout is already recorded on a payslip',
        ])->assertOk();
        $this->getJson($file)->assertOk();
        $this->putJson($edit, array_replace($revision, [
            'expected_version' => 2, 'external_register' => null, 'external_register_removal_reason' => 'Correct the reviewed source register',
        ]))->assertOk();
        $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.employees.total', 2);
        $this->getJson($edit.'/history'.$query)->assertOk()->assertJsonPath('data.1.external_register.payment_count', 1)
            ->assertJsonPath('data.0.external_register_removal_reason', 'Correct the reviewed source register')->assertDontSee('22 Sample Lane');
    }

    public function test_annual_apit_can_file_from_reviewed_employer_evidence_without_any_paid_payslip_for_the_year(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $disk = 'apit_historical_employer_test_'.config('database.default');
        Storage::fake($disk);
        config(['tenant.documents.disk' => $disk]);
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        [$scope, $other, , $run] = $this->financeFixture(employerProfile: [
            'legal_name' => 'Current Workspace Employer', 'tin' => '100987654', 'address_line_1' => 'Current address',
        ]);
        $employee = $this->withTenantExecutionContext($scope['tenant_id'], fn () => $run->payslips()
            ->whereRelation('employee', 'employee_number', 'EMPLOYEE')->sole()->employee()->firstOrFail());
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token'));
        $directory = '/api/v1/payroll/apit-annual-employers';
        $query = '?'.http_build_query($scope);
        $review = $scope + [
            'year' => 2025, 'tin' => '100923456', 'legal_name' => 'Earlier Payroll Employer', 'evidence_reference' => 'Earlier employer return',
            'reviewed' => true, 'expected_version' => 0,
        ];
        $this->postJson($directory, array_replace($review, ['year' => 2027]))->assertUnprocessable()->assertJsonValidationErrors('year');
        $id = $this->postJson($directory, $review)->assertCreated()->assertJsonPath('data.tin_ending', '3456')
            ->assertDontSee('100923456')->json('data.id');
        $this->postJson($directory, $review)->assertConflict();
        $this->getJson($directory.$query)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $id);
        $path = "$directory/$id/review";
        $otherQuery = '?'.http_build_query(array_replace($scope, ['organization_unit_id' => $other]));
        $this->getJson($path.$otherQuery)->assertNotFound();
        $this->getJson($path.$query)->assertOk()->assertJsonPath('data.assessment_start', '2025-04-01')->assertJsonPath('data.employees.total', 0);
        $this->getJson($path.'/external-register/employees'.$query.'&search=EMPLOYEE')->assertOk()->assertJsonPath('data.0.id', $employee->id);
        $register = $path.'/external-register/'.$employee->id;
        $this->putJson('/api/v1/hr/employees/'.$employee->id.'/tax-identity', $scope + [
            'expected_version' => 0, 'legal_name' => 'Earlier Payroll Employee', 'identity_type' => 'nic', 'identity_number' => '920123456V',
            'tin' => '020123456', 'reviewed' => true, 'evidence_reference' => 'Reviewed tax identity',
        ])->assertOk();
        $patch = $scope + [
            'expected_version' => 0, 'employer_token' => $this->getJson($register.$query)->assertOk()->json('data.employer_token'),
            'pay_sheet_serial' => 'PREV-001', 'reviewed' => true,
            'periods' => [['from' => '2025-04-01', 'through' => '2026-03-31', 'classification' => 'primary', 'evidence_reference' => 'Earlier employment declaration']],
            'filing' => [
                'name_with_initials' => 'E. Employee', 'designation' => 'Analyst', 'employment_from' => '2025-04-01', 'employment_through' => '2026-03-31',
                'evidence_reference' => 'Service record', 'expected_identity_version' => 1,
            ],
            'external_register' => [
                'expected_identity_version' => 1, 'evidence_reference' => 'Historical pay sheet', 'payments' => [
                    ['payout_date' => '2026-01-31', 'taxable_cash' => '100000.006', 'taxable_non_cash' => '1000.006', 'tax_on_tax' => '0',
                        'excluded_benefits' => '0.006', 'employee_withholding' => '3000.006'],
                    ['payout_date' => '2026-02-28', 'taxable_cash' => '49999.996', 'taxable_non_cash' => '500.996', 'tax_on_tax' => '0',
                        'excluded_benefits' => '20.996', 'employee_withholding' => '1499.996'],
                    ['payout_date' => '2026-03-31', 'taxable_cash' => '49999.998', 'taxable_non_cash' => '998.998', 'tax_on_tax' => '0',
                        'excluded_benefits' => '28.998', 'employee_withholding' => '1499.998'],
                ],
            ],
        ];
        $this->putJson($register, $patch)->assertOk()->assertJsonPath('data.external_register.payment_count', 3);
        $this->getJson($register.'/history'.$query)->assertOk()->assertJsonPath('data.0.external_register.evidence_reference', 'Historical pay sheet');
        $this->getJson($path.$query)->assertOk()->assertJsonPath('data.employees.data.0.payment_count', 0)
            ->assertJsonPath('data.employees.data.0.schedule', 'schedule_01')->assertJsonPath('data.totals.primary', '6000.000000');
        $contents = $this->getJson($path.'/worksheet'.$query.'&schedule=01&reconciled=1')->assertOk()->streamedContent();
        self::assertStringContainsString('PREV-001', $contents);
        self::assertStringContainsString('202500.00', $contents);
        self::assertStringContainsString('020123456', $contents);
        $this->getJson($path.'/statement'.$otherQuery)->assertNotFound();
        $this->getJson($path.'/statement'.$query)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.annual.B', ['employee_count' => 1, 'gross' => '202500.00', 'tax_deducted' => '6000.00'])
            ->assertJsonPath('data.primary_bands.0.employee_count', 1)->assertJsonPath('data.primary_bands.0.upper_limit', '1800000.00')
            ->assertJsonPath('data.months.9', ['month' => '2026-01', 'excluded' => '0.01', 'gross' => '101000.02', 'tax_deducted' => '3000.01', 'recorded_remittance' => '0.00'])
            ->assertJsonPath('data.months.10', ['month' => '2026-02', 'excluded' => '20.99', 'gross' => '50500.98', 'tax_deducted' => '1499.99', 'recorded_remittance' => '0.00'])
            ->assertJsonPath('data.monthly_total', ['excluded' => '50.00', 'gross' => '202500.00', 'tax_deducted' => '6000.00', 'recorded_remittance' => '0.00'])
            ->assertDontSee('020123456')->assertDontSee('Historical pay sheet');
        $this->getJson($path.'/statement/worksheet'.$query)->assertUnprocessable()->assertJsonValidationErrors('reconciled');
        $statementCsv = $this->getJson($path.'/statement/worksheet'.$query.'&reconciled=1')->assertOk()
            ->assertDownload('apit-2025-2026-statement-reconciliation.csv')->streamedContent();
        self::assertStringContainsString('2026-02,20.99,50500.98,1499.99,0.00', $statementCsv);
        self::assertStringContainsString('Total,50.00,202500.00,6000.00,0.00', $statementCsv);
        self::assertStringNotContainsString('020123456', $statementCsv);
        $certificatePath = '/api/v1/payroll/apit-certificates/external/employers/';
        $certificateSuffix = '/employees/'.$employee->id;
        $this->getJson($certificatePath.$id.$certificateSuffix.$query)->assertUnprocessable()->assertJsonValidationErrors('employer');
        $withdraw = $scope + ['expected_version' => 1, 'reason' => 'Earlier review corrected'];
        $this->postJson("$directory/$id/withdraw", $withdraw)->assertConflict();
        $revision = $scope + ['expected_version' => 1, 'legal_name' => 'Earlier Payroll Employer Ltd', 'evidence_reference' => 'Corrected employer evidence', 'reviewed' => true];
        $this->putJson("$directory/$id", $revision + ['certificate_evidence' => [
            'address' => 'Historic registered address', 'authority_reference' => 'Employer authorization reference', 'reviewed' => false,
        ]])->assertUnprocessable()->assertJsonValidationErrors('certificate_evidence.reviewed');
        $revision['certificate_evidence'] = [
            'address' => 'Historic registered address', 'authority_reference' => 'Employer authorization reference', 'reviewed' => true,
        ];
        $newId = $this->putJson("$directory/$id", $revision)->assertOk()->assertJsonPath('data.row_version', 2)->json('data.id');
        $this->putJson("$directory/$id", $revision)->assertConflict();
        $this->getJson($path.$query)->assertConflict();
        $this->getJson("$directory/$newId/history".$query)->assertOk()->assertJsonPath('data.1.legal_name', 'Earlier Payroll Employer');
        $this->getJson("$directory/$newId/review".$query)->assertOk()->assertJsonPath('data.employer_name', 'Earlier Payroll Employer Ltd')
            ->assertJsonPath('data.employees.total', 1);
        $this->withTenantExecutionContext($scope['tenant_id'], function () use ($employee, $other): void {
            $employee->update(['organization_unit_id' => $other]);
        });
        $this->getJson("$directory/$newId/review".$query)->assertOk()
            ->assertJsonPath('data.employees.data.0.workspace_register_employee_id', $employee->id);
        $this->getJson("$directory/$newId/review/external-register/employees".$query.'&search='.$employee->employee_number)
            ->assertOk()->assertJsonPath('data', []);
        $this->getJson("$directory/$newId/review/external-register/".$employee->id.$query)->assertOk()
            ->assertJsonPath('data.external_register_current', true);
        $historical = $certificatePath.$newId.$certificateSuffix;
        $this->getJson($historical.$otherQuery)->assertNotFound();
        $this->getJson($historical.$query)->assertOk()
            ->assertJsonPath('data.employer.tin_ending', '3456')->assertJsonPath('data.amounts.taxable_cash', '200000.000000')
            ->assertJsonPath('data.service_from', '2025-04-01')->assertDontSee('100923456');
        $certificate = $scope + [
            'service_from' => '2025-04-01', 'service_through' => '2026-03-31', 'signed_on' => '2026-12-18',
            'form_reference' => 'A.P.I.T. / T.10 (2026-Amended)', 'register_checked' => true, 'remitted' => '6000',
            'remittance_reference' => 'Original remittance receipt', 'arrears_credit' => '0',
        ];
        $this->postJson($historical.'/prepare', array_replace($certificate, ['service_from' => '2025-05-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('service_through');
        $this->postJson($historical.'/prepare', array_replace($certificate, ['arrears_credit' => '1']))
            ->assertUnprocessable()->assertJsonValidationErrors('arrears_credit_reference');
        $fingerprint = $this->postJson($historical.'/prepare', $certificate)->assertOk()
            ->assertJsonPath('data.worksheet.employer.tin', '100923456')
            ->assertJsonPath('data.worksheet.employer.address', 'Historic registered address')
            ->assertJsonPath('data.worksheet.amounts.gross_taxable_remuneration', '202500.000000')
            ->assertJsonPath('data.worksheet.amounts.remitted', '6000.000000')
            ->assertJsonMissingPath('data.evidence')->json('data.fingerprint');
        $revision['expected_version'] = 2;
        $revision['certificate_evidence']['authority_reference'] = 'Reviewed signing mandate';
        $currentId = $this->putJson("$directory/$newId", $revision)->assertOk()->json('data.id');
        $current = $certificatePath.$currentId.$certificateSuffix;
        $bytes = $this->sampleSignedCertificate('Historical employer certificate');
        $upload = fn (string $prepared): array => $certificate + [
            'fingerprint' => $prepared, 'signed_and_checked' => true, 'certificate' => UploadedFile::fake()->createWithContent('historic.pdf', $bytes),
        ];
        $this->post($historical.'/issue', $upload($fingerprint), ['Accept' => 'application/json'])->assertConflict();
        $this->post($current.'/issue', $upload($fingerprint), ['Accept' => 'application/json'])->assertConflict();
        $prepared = $this->postJson($current.'/prepare', $certificate)->assertOk()->json('data.fingerprint');
        $issued = $this->post($current.'/issue', $upload($prepared), ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $stored = $this->withTenantExecutionContext($scope['tenant_id'], fn () => PayrollApitCertificate::query()->findOrFail($issued)->evidence);
        self::assertSame($currentId, $stored['external_payroll']['employer_review_id']);
        self::assertSame('Reviewed signing mandate', $stored['external_payroll']['authority_reference']);
        self::assertTrue($stored['external_payroll']['register_checked']);
        self::assertSame('Historic registered address', $stored['fields']['employer']['address']);
        self::assertCount(1, Storage::disk($disk)->allFiles());
        $this->putJson("$directory/$currentId/review/external-register/".$employee->id, array_replace($patch, [
            'expected_version' => 1, 'external_register' => null, 'external_register_removal_reason' => 'Correct payer in original evidence',
        ]))->assertOk();
        $this->getJson($current.$query)->assertUnprocessable()->assertJsonValidationErrors('coverage');
        $withdrawn = $this->postJson("$directory/$currentId/withdraw", array_replace($withdraw, ['expected_version' => 3]))->assertOk()
            ->assertJsonPath('data.withdrawal_reason', 'Earlier review corrected')->json('data.id');
        $this->getJson("$directory/$withdrawn/review".$query)->assertConflict();
        $this->getJson($directory.$query)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.row_version', 4);
        $download = $this->get('/api/v1/payroll/apit-certificates/'.$issued.'/file'.$query)->assertOk();
        self::assertSame($bytes, $download->streamedContent());
    }

    public function test_regular_statement_uses_the_actual_remittance_month_and_excludes_removed_matches(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(CarbonImmutable::parse('2026-03-31 12:00:00', 'UTC'));
        [$scope, $other, , $march, $account, , $bank, $currency] = $this->financeFixture('2026-03', '31', [
            'legal_name' => 'Year Boundary Employer', 'tin' => '100987654', 'address_line_1' => 'Verified employer address',
        ]);
        $slip = $this->withTenantExecutionContext($scope['tenant_id'], fn () => $march->payslips()
            ->whereRelation('employee', 'employee_number', 'EMPLOYEE')->sole());
        $this->travelTo(CarbonImmutable::parse('2026-04-15 12:00:00', 'UTC'));
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token'));
        $receipt = $this->postJson('/api/v1/finance/journals', $scope + [
            'journal_type' => 'payment', 'journal_date' => '2026-04-15', 'currency_id' => $currency,
            'lines' => [
                ['line_number' => 1, 'account_id' => $account, 'debit' => '85'],
                ['line_number' => 2, 'account_id' => $bank, 'credit' => '85'],
            ],
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/finance/journals/'.$receipt['id'].'/post', $scope)->assertOk();
        $matches = '/api/v1/payroll/pay-runs/'.$march->id.'/apit-remittances';
        $version = $this->postJson($matches, $scope + [
            'expected_version' => $march->row_version, 'reference' => 'March APIT paid in April',
            'liability_line_id' => $receipt['lines'][0]['id'], 'funding_line_id' => $receipt['lines'][1]['id'],
            'allocations' => [['payslip_id' => $slip->id, 'amount' => '70.000001']],
        ])->assertCreated()->json('row_version');
        $query = '?'.http_build_query($scope);
        $previous = '/api/v1/payroll/payslips/'.$slip->id.'/apit-annual-review/statement';
        $report = $this->getJson($previous.$query)->assertOk()->assertJsonPath('data.months.11.month', '2026-03')
            ->assertJsonPath('data.months.11.recorded_remittance', '0.00')->assertJsonPath('data.monthly_total.recorded_remittance', '0.00');
        self::assertFalse($report->json('data.remittance_coverage_issue'));
        $newYear = '/api/v1/payroll/apit-annual-employers';
        $id = $this->postJson($newYear, $scope + [
            'year' => 2026, 'tin' => '100987654', 'legal_name' => 'Year Boundary Employer', 'evidence_reference' => 'Confirmed employer pay sheet',
            'reviewed' => true, 'expected_version' => 0,
        ])->assertCreated()->json('data.id');
        $current = "$newYear/$id/review/statement";
        $this->getJson($current.$query)->assertOk()->assertJsonPath('data.months.0.month', '2026-04')
            ->assertJsonPath('data.months.0.tax_deducted', '0.00')->assertJsonPath('data.months.0.recorded_remittance', '70.00')
            ->assertJsonPath('data.monthly_total.recorded_remittance', '70.00');
        $payments = $current.'/payments';
        $input = $scope + ['month' => '2026-04', 'expected_version' => 0, 'expected_regular_matched' => '70.00',
            'expected_terminal_matched' => '0.00', 'regular_paid' => '85.25', 'terminal_paid' => '5.00',
            'reference' => 'IRD receipts and monthly ledger', 'reviewed' => true];
        $this->putJson($payments, $input)->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->travelTo(CarbonImmutable::parse('2026-05-04 12:00:00', 'UTC'));
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token'));
        $this->putJson($payments, array_replace($input, ['month' => '2026-03']))->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->putJson($payments, $input)->assertUnprocessable()->assertJsonValidationErrors('difference_reason');
        $input['difference_reason'] = 'Two external payments verified against the IRD ledger';
        $this->putJson($payments, array_replace($input, ['expected_regular_matched' => '69.00']))->assertConflict();
        $this->putJson($payments, $input)->assertCreated()->assertJsonPath('data.row_version', 1)
            ->assertJsonPath('data.regular_paid', '85.25')->assertJsonPath('data.terminal_paid', '5.00');
        $this->putJson($payments, $input)->assertConflict();
        $this->getJson($current.$query)->assertOk()->assertJsonPath('data.payment_reviews.2026-04.status', 'verified')
            ->assertJsonPath('data.payment_reviews.2026-04.regular_verified', '85.25')->assertJsonPath('data.payment_reviews.2026-04.terminal_verified', '5.00')
            ->assertJsonPath('data.months.0.recorded_remittance', '70.00')->assertDontSee('100987654');
        $csv = $this->getJson($current.'/worksheet'.$query.'&reconciled=1')->assertOk()->streamedContent();
        self::assertStringContainsString('2026-04,0.00,0.00,0.00,70.00,0.00,0.00,0.00,85.25,5.00', $csv);
        self::assertStringContainsString('Total,0.00,0.00,0.00,70.00,0.00,0.00,0.00,,', $csv);
        $record = $this->getJson($matches.'/history'.$query)->assertOk()->json('data.0.id');
        $this->postJson("$matches/$record/remove", $scope + ['expected_version' => $version, 'reason' => 'Corrected remittance allocation'])->assertOk();
        $this->getJson($current.$query)->assertOk()->assertJsonPath('data.months.0.recorded_remittance', '0.00')
            ->assertJsonPath('data.payment_reviews.2026-04.status', 'stale')->assertJsonPath('data.payment_reviews.2026-04.regular_verified', null)
            ->assertJsonPath('data.payment_reviews.2026-04.review.regular_paid', '85.25');
        $this->putJson($payments, array_replace($input, ['expected_version' => 1, 'expected_regular_matched' => '0.00']))
            ->assertCreated()->assertJsonPath('data.row_version', 2);
        $this->postJson($payments.'/withdraw', $scope + ['month' => '2026-04', 'expected_version' => 2, 'reason' => 'Awaiting an IRD ledger correction'])
            ->assertCreated()->assertJsonPath('data.row_version', 3);
        $this->getJson($current.$query)->assertOk()->assertJsonPath('data.payment_reviews.2026-04.status', 'withdrawn')
            ->assertJsonPath('data.payment_reviews.2026-04.terminal_verified', null);
        $this->getJson($payments.'/history'.$query.'&month=2026-04')->assertOk()->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.withdrawal_reason', 'Awaiting an IRD ledger correction')
            ->assertJsonPath('data.1.regular_matched', '0.00')->assertJsonPath('data.2.regular_matched', '70.00');

        $this->travelTo(CarbonImmutable::parse('2027-04-02 12:00:00', 'UTC'));
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token'));
        $branch = array_replace($scope, ['organization_unit_id' => $other]);
        $branchId = $this->postJson($newYear, $branch + [
            'year' => 2026, 'tin' => '100987654', 'legal_name' => 'Year Boundary Employer', 'evidence_reference' => 'Confirmed branch employer',
            'reviewed' => true, 'expected_version' => 0,
        ])->assertCreated()->json('data.id');
        $branchPayments = "$newYear/$branchId/review/statement/payments";
        $replacement = array_replace($input, $branch, ['expected_regular_matched' => '0.00']);
        $this->putJson($branchPayments, $replacement)->assertConflict();
        $this->putJson($branchPayments, array_replace($replacement, ['expected_version' => 3]))->assertCreated()->assertJsonPath('data.row_version', 4);
        for ($date = CarbonImmutable::parse('2026-05-01'); $date < CarbonImmutable::parse('2027-04-01'); $date = $date->addMonth()) {
            $this->putJson($payments, array_replace($input, ['month' => $date->format('Y-m'), 'expected_regular_matched' => '0.00',
                'regular_paid' => '0.00', 'terminal_paid' => '0.00', 'difference_reason' => null]))->assertCreated();
        }
        $this->getJson($current.$query)->assertOk()->assertJsonPath('data.verified_payments_total', ['regular' => '85.25', 'terminal' => '5.00']);
        $report = $this->getJson($current.'/worksheet'.$query.'&reconciled=1')->assertOk()->streamedContent();
        self::assertStringContainsString('Total,0.00,0.00,0.00,0.00,0.00,0.00,0.00,85.25,5.00', $report);

        $viewerEmail = 'limited-apit-review@example.test';
        $tenant = $scope['tenant_id'];
        $viewer = TenantUserFixture::create(['tenant_id' => $tenant, 'email' => $viewerEmail]);
        TenantAuthenticationFixture::provision($tenant, $viewer, $viewerEmail);
        $this->withTenantExecutionContext($tenant, function () use ($scope, $viewer, $tenant): void {
            UserOrganizationUnitModel::query()->create($scope + ['user_id' => $viewer, 'status' => 'active', 'is_default' => true, 'default_marker' => 'default']);
            foreach ([PayrollAuthorizationService::VIEW_PAYROLL, PayrollAuthorizationService::REVIEW_APIT_CERTIFICATES] as $permission) {
                UserPermissionModel::query()->create(['tenant_id' => $tenant, 'user_id' => $viewer,
                    'permission_id' => PermissionModel::query()->where('name', $permission)->sole()->id]);
            }
        });
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => $viewerEmail, 'password' => 'secret-password',
        ])->assertOk()->json('token'));
        $this->getJson($current.$query)->assertOk()->assertJsonPath('data.payment_reviews.2026-04.status', 'outside_access')
            ->assertJsonPath('data.payment_reviews.2026-04.review', null)->assertJsonPath('data.verified_payments_total', null);
        $this->getJson($payments.'/history'.$query.'&month=2026-04')->assertOk()->assertJsonPath('total', 3);
        $this->putJson($payments, $input)->assertForbidden();
    }

    public function test_annual_apit_blocks_earlier_register_that_repeats_a_posted_payout(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        [$scope, , $actor, $run] = $this->financeFixture(employerProfile: [
            'legal_name' => 'Annual Review Employer', 'tin' => '100987654', 'address_line_1' => 'Annual employer address',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-19 12:00:00', 'UTC'));
        $supplement = $this->withTenantExecutionContext($scope['tenant_id'], function () use ($scope, $actor, $run): PayrollPayslip {
            $original = $run->payslips()->whereRelation('employee', 'employee_number', 'EMPLOYEE')->sole();
            $supplement = $this->postEmployerTestSupplement($scope, $original->employee_id, $actor, '2026-12-19', '50', '5');
            $supplement->assessmentYearWithholding()->create([
                'tenant_id' => $scope['tenant_id'], 'payer_workspace_id' => $scope['organization_unit_id'], 'year_start' => '2026-04-01',
                'opening_through' => '2026-12-18', 'opening_taxable_pay' => '1000', 'opening_withheld' => '100',
                'opening_reference' => 'Legacy carried balance', 'cumulative_taxable_pay' => '1050',
                'withheld_before' => '100', 'tax_due' => '105',
            ]);

            return $supplement;
        });
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token'));
        $this->putJson('/api/v1/hr/employees/'.$supplement->employee_id.'/tax-identity', $scope + [
            'expected_version' => 0, 'legal_name' => 'Payroll employee', 'identity_type' => 'nic', 'identity_number' => '901234567V',
            'tin' => '001234567', 'evidence_reference' => 'Employee review', 'reviewed' => true,
        ])->assertOk();
        $path = '/api/v1/payroll/payslips/'.$supplement->id;
        $review = $path.'/apit-certificate-review';
        $query = '?'.http_build_query($scope);
        $token = $this->getJson($review.$query)->assertOk()->json('data.employer_token');
        $this->putJson($review.'/evidence', $scope + [
            'expected_version' => 0, 'employer_token' => $token, 'pay_sheet_serial' => '0001',
            'reviewed' => true, 'periods' => [['from' => '2026-12-01', 'through' => '2026-12-31', 'classification' => 'primary', 'evidence_reference' => 'Declaration']],
            'opening_review' => ['evidence_reference' => 'Register with duplicate payout', 'expected_identity_version' => 1, 'payments' => [[
                'payout_date' => '2026-12-18', 'taxable_cash' => '1000', 'taxable_non_cash' => '0', 'tax_on_tax' => '0',
                'excluded_benefits' => '0', 'employee_withholding' => '100',
            ]]],
        ])->assertOk();
        $row = $this->getJson($path.'/apit-annual-review'.$query)->assertOk()
            ->assertJsonPath('data.employees.data.0.amounts.gross_taxable_remuneration', '1050.000000')
            ->assertJsonPath('data.employees.data.0.external_payment_count', 0)
            ->assertDontSee('Register with duplicate payout')->json('data.employees.data.0');
        self::assertContains('external_payroll_overlap', $row['checks']);
        $this->getJson($path.'/apit-annual-review/worksheet'.$query.'&schedule=01&reconciled=1')->assertUnprocessable();
    }

    public function test_signed_apit_certificate_retains_its_worksheet_and_records_actual_delivery_once(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $disk = 'apit_certificate_test_'.config('database.default');
        Storage::fake($disk);
        config(['tenant.documents.disk' => $disk]);
        $this->travelTo(CarbonImmutable::parse('2026-03-31 12:00:00', 'UTC'));
        [$scope, $other, , $run] = $this->financeFixture('2026-03', '31', [
            'legal_name' => 'Certificate Employer', 'tin' => '100987654', 'address_line_1' => 'Original legal address',
        ]);
        $slip = $this->withTenantExecutionContext($scope['tenant_id'], fn () => $run->payslips()
            ->whereRelation('employee', 'employee_number', 'EMPLOYEE')->sole());
        $identityPath = '/api/v1/hr/employees/'.$slip->employee_id.'/tax-identity';
        $identity = [
            'legal_name' => 'Employee Legal Name', 'tin' => '012345678', 'identity_type' => 'nic', 'identity_number' => '901234567V',
            'evidence_reference' => 'Verified identity', 'reviewed' => true,
        ];
        $this->putJson($identityPath, $scope + $identity + ['expected_version' => 0])->assertOk();
        $review = '/api/v1/payroll/payslips/'.$slip->id.'/apit-certificate-review';
        $registry = '/api/v1/payroll/apit-certificates';
        $query = '?'.http_build_query($scope);
        $token = $this->getJson($review.$query)->assertOk()->json('data.employer_token');
        $this->putJson($review.'/evidence', $scope + [
            'expected_version' => 0, 'employer_token' => $token, 'pay_sheet_serial' => 'APIT-EMP-44', 'reviewed' => true,
            'periods' => [[
                'from' => '2026-03-01', 'through' => '2026-03-31', 'classification' => 'primary', 'evidence_reference' => 'Signed declaration',
            ]],
        ])->assertOk();
        $request = $scope + [
            'service_from' => '2026-03-01', 'service_through' => '2026-03-31', 'signed_on' => '2026-03-31',
            'form_reference' => 'A.P.I.T. / T.10 (2026-Amended)',
        ];
        $this->postJson($review.'/issuance/prepare', $request)->assertUnprocessable()->assertJsonValidationErrors('signed_on');
        $this->travelTo(CarbonImmutable::parse('2026-04-15 12:00:00', 'UTC'));
        $this->withToken($this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $scope['organization_unit_id'], 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token'));
        $request['signed_on'] = '2026-04-15';
        $prepared = $this->postJson($review.'/issuance/prepare', $request)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.worksheet.employer.tin', '100987654')->assertJsonPath('data.worksheet.employee.identity_number', '901234567V')
            ->assertJsonPath('data.worksheet.due_on', '2026-04-30')->assertJsonPath('data.worksheet.pay_sheet_serial', 'APIT-EMP-44')
            ->assertJsonPath('data.worksheet.amounts.employee_withholding', '100.000000')->assertJsonPath('data.worksheet.amounts.remitted', '0.000000')
            ->assertJsonMissingPath('data.evidence')->json('data.fingerprint');
        $firstPdf = $this->sampleSignedCertificate('First certificate');
        $pdf = fn () => UploadedFile::fake()->createWithContent('signed.pdf', $firstPdf);
        $this->post($review.'/issuance', $request + ['fingerprint' => $prepared, 'signed_and_checked' => true, 'certificate' => $pdf()],
            ['Accept' => 'application/json'])->assertCreated()->assertDontSee('012345678')->assertJsonPath('data.delivered_on', null);
        $list = $this->getJson($registry.$query)->assertOk()->assertJsonPath('total', 1)->json('data.0');
        $filePath = $registry.'/'.$list['id'].'/file';
        $download = $this->get($filePath.$query)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        self::assertSame($firstPdf, $download->streamedContent());
        $this->get($filePath.'?'.http_build_query(array_replace($scope, ['organization_unit_id' => $other])))->assertNotFound();
        $this->post($review.'/issuance', $request + ['fingerprint' => $prepared, 'signed_and_checked' => true, 'certificate' => $pdf()],
            ['Accept' => 'application/json'])->assertConflict();
        self::assertCount(1, Storage::disk($disk)->allFiles());

        $delivery = $registry.'/'.$list['id'].'/delivery';
        $delivered = $scope + ['expected_version' => 1, 'delivered_on' => '2026-04-15', 'delivery_method' => 'hand_delivery', 'delivery_reference' => 'Signed receipt 14'];
        $this->postJson($delivery, array_replace($delivered, ['delivered_on' => '2026-04-14']))->assertUnprocessable()->assertJsonValidationErrors('delivered_on');
        $this->postJson($delivery, $delivered)->assertOk()->assertJsonPath('data.delivered_on', '2026-04-15')
            ->assertJsonPath('data.row_version', 2)->assertJsonPath('data.delivery_reference', 'Signed receipt 14');
        $this->postJson($delivery, $delivered)->assertConflict();

        $this->putJson($identityPath, $scope + array_replace($identity, ['legal_name' => 'Corrected Employee Legal Name']) + ['expected_version' => 1])->assertOk();
        $newWorksheet = $this->postJson($review.'/issuance/prepare', $request)->assertOk()
            ->assertJsonPath('data.replaces_number', $list['certificate_number'])->assertJsonPath('data.worksheet.employee.legal_name', 'Corrected Employee Legal Name')
            ->json('data.fingerprint');
        $secondPdf = $this->sampleSignedCertificate('Corrected certificate');
        $replacement = $request + ['fingerprint' => $newWorksheet, 'signed_and_checked' => true];
        $this->post($review.'/issuance', $replacement + ['certificate' => UploadedFile::fake()->createWithContent('signed.pdf', $secondPdf)],
            ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('replace');
        $this->post($review.'/issuance', $replacement + ['replace' => true, 'certificate' => UploadedFile::fake()->createWithContent('signed.pdf', $secondPdf)],
            ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.employee_name', 'Corrected Employee Legal Name');
        $this->getJson($registry.$query)->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.1.employee_name', 'Employee Legal Name')->assertJsonPath('data.1.superseded', true)
            ->assertJsonPath('data.1.delivered_on', '2026-04-15')->assertJsonPath('data.0.delivered_on', null);
        self::assertCount(2, Storage::disk($disk)->allFiles());

        $this->putJson($identityPath, $scope + array_replace($identity, ['tin' => null]) + [
            'expected_version' => 2, 'tin_not_required_year' => 2025, 'tin_not_required_reference' => 'Reviewed registration basis',
        ])->assertOk();
        $this->postJson($review.'/issuance/prepare', $request)->assertUnprocessable()->assertJsonValidationErrors('employee');
        $this->putJson($identityPath, $scope + array_replace($identity, ['identity_type' => 'passport', 'identity_number' => 'B1005678'])
            + ['expected_version' => 3])->assertOk();
        $this->postJson($review.'/issuance/prepare', $request)->assertUnprocessable()->assertJsonValidationErrors('passport_instruction_reference');
        $this->postJson($review.'/issuance/prepare', $request + ['passport_instruction_reference' => 'IRD response IRD-401'])
            ->assertOk()->assertJsonPath('data.worksheet.employee.identity_type', 'passport')
            ->assertJsonPath('data.worksheet.passport_instruction_reference', 'IRD response IRD-401');
    }

    public function test_employee_certificate_portal_binds_publication_to_the_linked_account_and_keeps_receipt_evidence(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-04-15 12:00:00', 'UTC'));
        [$scope, $other, $issuer, $run] = $this->financeFixture('2026-04', '15');
        $tenant = $scope['tenant_id'];
        $disk = 'apit_portal_test_'.config('database.default');
        Storage::fake($disk);
        config(['tenant.documents.disk' => $disk]);
        $registry = '/api/v1/payroll/apit-certificates';
        $portal = '/api/v1/payroll/my-tax-certificates';
        $query = '?'.http_build_query($scope);
        $login = fn (string $email, int $unit): string => $this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $unit, 'identifier' => $email, 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $issuerToken = $login('apit-remittance@example.test', $scope['organization_unit_id']);
        [$employee, $recipient, $successor] = $this->withTenantExecutionContext($tenant, function () use ($tenant, $other, $run): array {
            $accounts = [];
            foreach (['employee', 'successor'] as $name) {
                $email = $name.'@portal.example.test';
                $accounts[] = $account = TenantUserFixture::create(['tenant_id' => $tenant, 'email' => $email]);
                TenantAuthenticationFixture::provision($tenant, $account, $email);
                UserOrganizationUnitModel::query()->create([
                    'tenant_id' => $tenant, 'user_id' => $account, 'organization_unit_id' => $other,
                    'status' => 'active', 'is_default' => true, 'default_marker' => 'default',
                ]);
            }
            $employee = $run->payslips()->whereRelation('employee', 'employee_number', 'EMPLOYEE')->sole()->employee()->firstOrFail();
            $employee->update(['user_id' => $accounts[0]]);

            return [$employee->id, ...$accounts];
        });
        $firstPdf = $this->sampleSignedCertificate('Signed employee portal certificate');
        $first = $this->storePortalCertificate($scope, $employee, $issuer, $firstPdf);
        $publish = $registry.'/'.$first->id.'/publish';

        $recipientToken = $login('employee@portal.example.test', $other);
        $successorToken = $login('successor@portal.example.test', $other);
        $this->withToken($recipientToken)->getJson($portal)->assertOk()->assertJsonPath('total', 0);
        $this->getJson($registry)->assertForbidden();
        $this->withToken($issuerToken)->getJson($registry.$query)->assertOk()
            ->assertJsonPath('data.0.portal_recipient.email', 'employee@portal.example.test');
        $this->postJson($publish, $scope + ['recipient_id' => $successor, 'expected_version' => 1])->assertConflict();
        $publishData = $scope + ['recipient_id' => $recipient, 'expected_version' => 1];
        $this->postJson($publish, $publishData)->assertOk();
        $this->postJson($publish, $publishData)->assertOk();
        $this->getJson($registry.$query)->assertOk()->assertJsonPath('data.0.delivered_on', null)
            ->assertJsonPath('data.0.portal_recipient.published', true);

        $publication = $this->withToken($recipientToken)->getJson($portal)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.certificate_number', $first->certificate_number)
            ->assertJsonMissingPath('data.0.employee_name')->assertJsonMissingPath('data.0.evidence')->json('data.0.id');
        $file = $portal.'/'.$publication.'/file';
        $acknowledge = $portal.'/'.$publication.'/acknowledge';
        $consent = ['expected_version' => 1, 'received' => true];
        $this->withToken($successorToken)->getJson($file)->assertNotFound();
        $this->postJson($acknowledge, $consent)->assertNotFound();
        $download = $this->withToken($recipientToken)->get($file)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        self::assertSame($firstPdf, $download->streamedContent());
        $this->postJson($acknowledge, ['expected_version' => 1])->assertUnprocessable();
        $this->postJson($acknowledge, array_replace($consent, ['expected_version' => 2]))->assertConflict();
        $this->postJson($acknowledge, $consent)->assertNoContent();
        $this->postJson($acknowledge, $consent)->assertNoContent();
        $this->getJson($portal)->assertOk()->assertJsonPath('data.0.row_version', 2)->assertJsonPath('data.0.acknowledged_on', '2026-04-15');
        $this->withToken($issuerToken)->getJson($registry.$query)->assertOk()->assertJsonPath('data.0.row_version', 2)
            ->assertJsonPath('data.0.delivery_method', 'secure_digital')->assertJsonPath('data.0.delivered_on', '2026-04-15');

        $second = $this->storePortalCertificate($scope, $employee, $issuer, $this->sampleSignedCertificate('Signed correction'), $first->id);
        $this->withToken($recipientToken)->getJson($portal)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.superseded', true);
        $this->withTenantExecutionContext($tenant, fn () => HrEmployee::query()->findOrFail($employee)->update(['user_id' => $successor]));
        $this->getJson($file)->assertNotFound();
        $this->postJson($acknowledge, $consent)->assertNotFound();
        $this->withToken($successorToken)->getJson($file)->assertNotFound();
        $this->getJson($portal)->assertOk()->assertJsonPath('total', 0);

        $this->withToken($issuerToken)->postJson($publish, $scope + ['recipient_id' => $successor, 'expected_version' => 2])->assertConflict();
        $secondPath = $registry.'/'.$second->id;
        $this->postJson($secondPath.'/delivery', $scope + [
            'expected_version' => 1, 'delivered_on' => '2026-04-15', 'delivery_method' => 'post', 'delivery_reference' => 'Postal receipt 40',
        ])->assertOk();
        $this->postJson($secondPath.'/publish', $scope + ['recipient_id' => $successor, 'expected_version' => 2])->assertOk();
        $this->withToken($recipientToken)->getJson($portal)->assertOk()->assertJsonPath('total', 0);
        $newPublication = $this->withToken($successorToken)->getJson($portal)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.certificate_number', $second->certificate_number)->json('data.0.id');
        $this->postJson($portal.'/'.$newPublication.'/acknowledge', $consent)->assertNoContent();
        $this->withToken($issuerToken)->getJson($registry.$query)->assertOk()->assertJsonPath('data.0.delivery_reference', 'Postal receipt 40')
            ->assertJsonPath('data.0.portal_recipient.acknowledged_on', '2026-04-15');
        $this->withTenantExecutionContext($tenant, function () use ($first, $recipient): void {
            $retained = $first->publications()->sole();
            self::assertSame($recipient, $retained->recipient_id);
            self::assertSame('2026-04-15', $retained->acknowledged_on->toDateString());
        });
    }

    private function storePortalCertificate(array $scope, int $employee, int $issuer, string $pdf, ?int $replaces = null): PayrollApitCertificate
    {
        $key = 'payroll/apit-certificates/'.Str::ulid().'.pdf';
        Storage::disk(config('tenant.documents.disk'))->put('tenants/'.$scope['tenant_id'].'/'.$key, $pdf);

        return $this->withTenantExecutionContext($scope['tenant_id'], fn () => PayrollApitCertificate::query()->create($scope + [
            'employee_id' => $employee, 'issued_by' => $issuer, 'replaces_id' => $replaces, 'certificate_number' => 'T10-'.Str::ulid(),
            'assessment_start' => '2025-04-01', 'signed_on' => '2026-04-15', 'due_on' => '2026-04-30',
            'file_key' => $key, 'file_checksum' => hash('sha256', $pdf),
            'evidence' => ['fields' => ['assessment_start' => '2025-04-01', 'assessment_end' => '2026-03-31',
                'employer' => ['legal_name' => 'Portal employer'], 'employee' => ['legal_name' => 'Portal employee']]],
        ]));
    }

    public function test_external_payroll_supports_t10_with_no_autoerp_payment_and_combines_disjoint_paid_evidence(): void
    {
        $disk = 'apit_external_test_'.config('database.default');
        Storage::fake($disk);
        config(['tenant.documents.disk' => $disk]);
        $this->travelTo(CarbonImmutable::parse('2026-03-31 12:00:00', 'UTC'));
        [$scope, $other, , $run] = $this->financeFixture('2026-03', '31', [
            'legal_name' => 'External records employer', 'tin' => '199887766', 'address_line_1' => 'Reviewed employer address',
        ]);
        $tenant = $scope['tenant_id'];
        [$employee, $slip] = $this->withTenantExecutionContext($tenant, function () use ($run, $scope, $tenant): array {
            $formerEmployee = app(EmployeeCreationService::class)->create(new CreateEmployeeData(
                tenantId: $tenant, organizationUnitId: $scope['organization_unit_id'], employeeNumber: 'EXT-PAY',
                firstName: 'Former', displayName: 'Former Employee', joinedDate: '2026-03-01', resignedDate: '2026-03-31', status: EmployeeStatus::Terminated,
            ));

            return [$formerEmployee->id, $run->payslips()->whereRelation('employee', 'employee_number', 'EMPLOYEE')->sole()];
        });
        $this->travelTo(CarbonImmutable::parse('2026-04-15 12:00:00', 'UTC'));
        $login = fn (int $workspace): string => $this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $workspace, 'identifier' => 'apit-remittance@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $issuerToken = $login($scope['organization_unit_id']);
        $this->withToken($issuerToken);
        $identity = ['legal_name' => 'Former Employee', 'tin' => '012345678', 'identity_type' => 'nic', 'identity_number' => '901234567V',
            'evidence_reference' => 'Reviewed tax record', 'reviewed' => true, 'expected_version' => 0];
        $formerIdentity = $scope + array_replace($identity, ['tin' => null, 'identity_type' => 'passport', 'identity_number' => 'P6789012'])
            + ['tin_not_required_year' => 2026, 'tin_not_required_reference' => 'Verified registration review APIT-2025'];
        $this->putJson('/api/v1/hr/employees/'.$employee.'/tax-identity', $formerIdentity)->assertOk();
        $this->putJson('/api/v1/hr/employees/'.$slip->employee_id.'/tax-identity', $scope + array_replace($identity, ['legal_name' => 'Regular Employee']))->assertOk();
        $base = '/api/v1/payroll/apit-certificates/external';
        $query = '?'.http_build_query($scope);
        $this->getJson($base.'/employees'.$query.'&search=EXT-PAY')->assertOk()->assertJsonPath('data.0.id', $employee);
        $review = '/api/v1/payroll/payslips/'.$slip->id.'/apit-certificate-review';
        $token = $this->getJson($review.$query)->assertOk()->json('data.employer_token');
        $this->putJson($review.'/evidence', $scope + [
            'expected_version' => 0, 'employer_token' => $token, 'pay_sheet_serial' => 'MARCH-EXT', 'reviewed' => true,
            'periods' => [['from' => '2026-03-01', 'through' => '2026-03-31', 'classification' => 'primary', 'evidence_reference' => 'Verified declaration']],
        ])->assertOk();
        $selection = $scope + [
            'employee_id' => $employee, 'service_from' => '2026-03-01', 'service_through' => '2026-03-31', 'signed_on' => '2026-04-15',
            'form_reference' => '2026 amended T-10',
            'external' => [
                'employer_tin' => '199887766', 'pay_sheet_serial' => 'MARCH-EXT', 'employment_classification' => 'primary',
                'reference' => 'March register and primary employment declaration', 'reviewed' => true,
                'payout_from' => '2026-03-10', 'payout_through' => '2026-03-10',
                'amounts' => ['taxable_cash' => '120.25', 'taxable_non_cash' => '10', 'tax_on_tax' => '0', 'excluded_benefits' => '5',
                    'employee_withholding' => '0', 'arrears_credit' => '0', 'remitted' => '0'],
            ],
        ];
        $prepare = $base.'/prepare';
        $this->postJson($prepare, array_replace_recursive($selection, ['external' => ['employer_tin' => '100887766']]))
            ->assertUnprocessable()->assertJsonValidationErrors('external.employer_tin');
        $this->postJson($prepare, array_replace_recursive($selection, ['external' => ['amounts' => ['taxable_cash' => '0', 'taxable_non_cash' => '0', 'excluded_benefits' => '0']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('external.amounts.taxable_cash');
        $this->postJson($prepare, array_replace_recursive($selection, ['external' => ['amounts' => ['remitted' => '2']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('external.remittance_reference');
        $this->withToken($login($other))->postJson($prepare, $selection)->assertNotFound();
        $this->withToken($issuerToken)->postJson($prepare, $selection)->assertUnprocessable()->assertJsonValidationErrors('employee');
        $this->putJson('/api/v1/hr/employees/'.$employee.'/tax-identity', array_replace($formerIdentity, [
            'expected_version' => 1, 'tin_not_required_year' => 2025,
        ]))->assertOk();
        $this->postJson($prepare, $selection)->assertUnprocessable()->assertJsonValidationErrors('passport_instruction_reference');
        $selection['passport_instruction_reference'] = 'IRD response APIT-104';
        $this->postJson($prepare, array_replace_recursive($selection, ['external' => ['amounts' => ['tax_on_tax' => '12.00']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('employee');
        $noAutoERP = $this->postJson($prepare, $selection)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.worksheet.amounts.gross_taxable_remuneration', '130.250000')
            ->assertJsonPath('data.worksheet.amounts.employee_withholding', '0.000000')
            ->assertJsonPath('data.worksheet.employee.tin', null)->assertJsonPath('data.worksheet.employee.tin_not_required_year', 2025)
            ->assertJsonPath('data.worksheet.employer.legal_name', 'External records employer')->json('data.fingerprint');
        $firstPdf = $this->sampleSignedCertificate('External payroll certificate for former employee');
        $upload = fn (array $details, string $fingerprint, string $pdf) => $this->post($base.'/issue', $details + [
            'fingerprint' => $fingerprint, 'signed_and_checked' => true, 'certificate' => UploadedFile::fake()->createWithContent('signed.pdf', $pdf),
        ], ['Accept' => 'application/json']);
        $upload(array_replace_recursive($selection, ['external' => ['reference' => 'Other register']]), $noAutoERP, $firstPdf)->assertConflict();
        $upload(array_replace($selection, ['passport_instruction_reference' => 'Another IRD response']), $noAutoERP, $firstPdf)->assertConflict();
        $first = $upload($selection, $noAutoERP, $firstPdf)->assertCreated()
            ->assertJsonPath('data.external_source.reference', $selection['external']['reference'])->json('data.id');
        $first = $this->withTenantExecutionContext($tenant, fn () => PayrollApitCertificate::query()->findOrFail($first));
        self::assertSame([], $first->evidence['sources']);
        self::assertSame($selection['external']['reference'], $first->evidence['external_payroll']['reference']);
        self::assertSame('Verified registration review APIT-2025', $first->evidence['fields']['employee']['tin_not_required_reference']);
        self::assertSame('IRD response APIT-104', $first->evidence['fields']['passport_instruction_reference']);
        self::assertSame($firstPdf, $this->get('/api/v1/payroll/apit-certificates/'.$first->id.'/file'.$query)->assertOk()->streamedContent());

        $mixedSource = array_replace_recursive($selection, ['employee_id' => $slip->employee_id, 'external' => [
            'amounts' => ['employee_withholding' => '12.50', 'remitted' => '5.00'], 'remittance_reference' => 'IRD receipt REG-58',
        ]]);
        $opening = $this->withTenantExecutionContext($tenant, fn () => $slip->assessmentYearWithholding()->create([
            'tenant_id' => $tenant, 'payer_workspace_id' => $scope['organization_unit_id'], 'year_start' => '2025-04-01',
            'opening_through' => '2026-03-10', 'opening_taxable_pay' => '130.25', 'opening_withheld' => '12.50',
            'opening_reference' => 'Verified balance brought forward', 'cumulative_taxable_pay' => '1130.25', 'withheld_before' => '12.50', 'tax_due' => '100',
        ]));
        $this->postJson($review.'/issuance/prepare', $mixedSource)->assertUnprocessable()->assertJsonValidationErrors('coverage');
        $this->postJson($prepare, array_replace_recursive($mixedSource, ['external' => ['amounts' => ['taxable_cash' => '100']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('coverage');
        $this->postJson($prepare, array_replace_recursive($mixedSource, ['external' => ['payout_through' => '2026-03-31']]))
            ->assertUnprocessable()->assertJsonValidationErrors('external.payout_through');
        $revision = $scope + [
            'expected_version' => 1, 'employer_token' => $token, 'pay_sheet_serial' => 'MARCH-EXT', 'reviewed' => true,
            'periods' => [['from' => '2026-03-01', 'through' => '2026-03-31', 'classification' => 'primary', 'evidence_reference' => 'Verified declaration']],
        ];
        $this->putJson($review.'/evidence', $revision + [
            'opening_review' => ['prior_employer_tin' => '299988877', 'evidence_reference' => 'Verified prior employer T-10', 'expected_identity_version' => 1],
        ])->assertOk();
        $this->postJson($review.'/issuance/prepare', $mixedSource)->assertOk()
            ->assertJsonPath('data.worksheet.amounts.gross_taxable_remuneration', '1000.000000')
            ->assertJsonPath('data.worksheet.amounts.employee_withholding', '100.000000')
            ->assertDontSee('299988877');
        $this->putJson($review.'/evidence', array_replace($revision, ['expected_version' => 2, 'opening_review' => null]))
            ->assertOk()->assertJsonPath('data.opening_review', null);
        $this->postJson($review.'/issuance/prepare', $mixedSource)->assertUnprocessable()->assertJsonValidationErrors('coverage');

        $mixed = $this->postJson($prepare, $mixedSource)->assertOk()
            ->assertJsonPath('data.worksheet.amounts.gross_taxable_remuneration', '1130.250000')
            ->assertJsonPath('data.worksheet.amounts.employee_withholding', '112.500000')->assertJsonPath('data.worksheet.amounts.remitted', '5.000000')
            ->assertJsonPath('data.worksheet.amounts.unmatched', '107.500000')->json('data.fingerprint');
        $second = $upload($mixedSource, $mixed, $this->sampleSignedCertificate('Combined payroll certificate'))->assertCreated()->json('data.id');
        $second = $this->withTenantExecutionContext($tenant, fn () => PayrollApitCertificate::query()->findOrFail($second));
        self::assertSame($slip->id, $second->evidence['sources'][0]['payslip_id']);
        self::assertSame([$opening->id], $second->evidence['external_payroll']['opening_evidence_ids']);
        $this->postJson($review.'/issuance/prepare', $mixedSource)->assertUnprocessable()->assertJsonValidationErrors('coverage');
        self::assertCount(2, Storage::disk($disk)->allFiles());
    }

    private function sampleSignedCertificate(string $text): string
    {
        $pdf = new Dompdf;
        $pdf->loadHtml('<p>'.e($text).'</p>');
        $pdf->render();

        return $pdf->output();
    }

    private function postEmployerTestSupplement(array $scope, int $employeeId, int $actor, string $date, string $amount, string $tax = '0'): PayrollPayslip
    {
        $period = PayrollPayPeriod::query()->create($scope + [
            'name' => 'Employer evidence '.$date, 'cycle_type' => PayrollCycleType::Monthly,
            'period_start' => $date, 'period_end' => $date, 'payout_date' => $date, 'total_working_days' => 1,
        ]);
        $adjustment = PayrollAdjustment::query()->create($scope + [
            'employee_id' => $employeeId, 'effective_pay_period_id' => $period->id,
            'adjustment_type' => AdjustmentType::Addition, 'amount' => $amount, 'reason' => 'Employer evidence',
        ]);
        $execution = app(PayRunExecutionService::class);
        $run = $execution->createOffCycleRun($scope['tenant_id'], $scope['organization_unit_id'], $actor, new CreateOffCyclePayRunData(
            $period->id, PayRunType::Supplementary, [$adjustment->id => $adjustment->row_version], '0', '0', $tax, 'Reviewed tax',
        ));
        $execution->approvePayRun($run->id, $actor);

        return $execution->payPayRun($run->id, $actor)->payslips()->sole();
    }

    private function provideSharedPayrollPostingProfile(array $scope): void
    {
        $original = FinancePostingProfile::query()->where($scope)->where('code', FinancePostingProfileCode::PayrollPayRun->value)
            ->with('rules')->sole();
        $shared = $original->replicate()->fill(['organization_unit_id' => null]);
        $shared->save();
        foreach ($original->rules as $rule) {
            $shared->rules()->save($rule->replicate());
        }
        $accounts = [];
        $assignments = FinanceAccountAssignment::query()->where($scope)->whereIn('account_role_id', $original->rules->pluck('account_role_id'))
            ->with('account')->get();
        foreach ($assignments as $assignment) {
            $originalAccount = $assignment->account;
            if (! isset($accounts[$originalAccount->id])) {
                $account = $originalAccount->replicate()->fill(['organization_unit_id' => null, 'code' => 'SHARED-'.$originalAccount->code]);
                $account->save();
                $accounts[$originalAccount->id] = $account->id;
            }
            $assignment->replicate()->fill(['organization_unit_id' => null, 'account_id' => $accounts[$originalAccount->id]])->save();
        }
    }

    private function financeFixture(string $month = '2026-12', string $lastDay = '18', ?array $employerProfile = null, bool $includeTaxFreeEmployee = false): array
    {
        $currency = CurrencyFixture::create(['code' => 'LKR', 'decimal_places' => 2]);
        $tenantId = (int) TenantModel::query()->create([
            'uuid' => (string) Str::uuid(), 'code' => 'AUTOERP', 'name' => 'APIT remittance test',
            'slug' => 'apit-remittance-test', 'status' => 'active', 'status_changed_at' => now(),
            'activated_at' => now(), 'base_currency_id' => $currency,
        ])->id;
        ActiveTenantSubscriptionFixture::create($tenantId);
        $workspace = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'code' => 'PAY', 'name' => 'Paying workspace']);
        $other = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'code' => 'OTHER', 'name' => 'Other workspace']);
        $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
        $email = 'apit-remittance@example.test';
        $actor = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => $email]);
        TenantAuthenticationFixture::provision($tenantId, $actor, $email);

        [$run, $account, $expense, $bank] = $this->withTenantExecutionContext($tenantId, function () use ($scope, $actor, $workspace, $other, $tenantId, $month, $lastDay, $employerProfile, $includeTaxFreeEmployee): array {
            foreach ([$workspace, $other] as $unit) {
                UserOrganizationUnitModel::query()->create([
                    'tenant_id' => $tenantId, 'user_id' => $actor, 'organization_unit_id' => $unit,
                    'status' => 'active', 'is_default' => $unit === $workspace, 'default_marker' => $unit === $workspace ? 'default' : null,
                ]);
            }
            $role = app(TenantAccessProvisionerInterface::class)->provision($tenantId);
            UserRoleModel::query()->create(['tenant_id' => $tenantId, 'user_id' => $actor, 'role_id' => $role['role_id']]);
            $this->seed(FinanceSeeder::class);
            if ($employerProfile !== null) {
                OrganizationUnitLegalProfileModel::query()->updateOrCreate($scope, $employerProfile);
            }
            $run = $this->postedPayroll($scope, $actor, $month, $lastDay, $includeTaxFreeEmployee);
            $lines = $run->financeJournal()->sole()->lines();

            return [
                $run,
                (clone $lines)->where('source_line_type', PayrollJournalPostingService::APIT_PAYABLE_LINE)->sole()->account_id,
                $lines->where('debit', '>', 0)->orderBy('line_number')->firstOrFail()->account_id,
                FinanceAccount::query()->where('is_bank_account', true)->where('is_posting_account', true)->firstOrFail()->id,
            ];
        });

        $token = $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $workspace, 'identifier' => $email, 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $this->withToken($token);

        return [$scope, $other, $actor, $run, $account, $expense, $bank, $currency];
    }

    private function verifyTerminalUsesSameBalance(array $scope, array $candidate, string $journalNumber): void
    {
        $id = $this->withTenantExecutionContext($scope['tenant_id'], fn () => app(EmployeeCreationService::class)->create(new CreateEmployeeData(
            tenantId: $scope['tenant_id'], organizationUnitId: $scope['organization_unit_id'], employeeNumber: 'RETIRED',
            firstName: 'Retired', displayName: 'Retired employee', joinedDate: '2024-12-01', resignedDate: '2026-11-30', status: EmployeeStatus::Terminated,
        ))->id);
        $endpoint = '/api/v1/payroll/terminal-benefits';
        $benefit = $this->postJson($endpoint, $scope + [
            'employee_id' => $id, 'assessment_reference' => 'Shared withholding payment', 'termination_date' => '2026-11-30',
            'retention_date' => '2026-12-15', 'taxable_remuneration' => '1750000.01', 'retiring_gratuity' => '5500000',
        ])->assertCreated()->json('data.id');
        $path = $endpoint.'/'.$benefit;
        $this->postJson($path.'/approve', $scope + ['expected_version' => 1])->assertOk();
        $this->postJson($path.'/post', $scope + ['expected_version' => 2, 'reference' => 'TERMINAL-BENEFIT'])->assertOk();
        $this->postJson($path.'/direction', $scope + [
            'expected_version' => 3, 'direction_received_date' => '2026-12-16', 'business_date' => '2026-12-18',
            'release_amount' => '20000', 'remit_amount' => '40000', 'reference' => 'TERMINAL-DIRECTION',
        ])->assertOk();
        $query = '?'.http_build_query($scope + ['payable' => 'ird_remittance', 'search' => $journalNumber]);
        $this->getJson($path.'/finance-payments'.$query)->assertOk()->assertJsonPath('data.0.id', $candidate['id'])
            ->assertJsonPath('data.0.available', '80.00')->assertJsonPath('data.0.funding_lines.0.available', '55.00');
        $match = $scope + [
            'expected_version' => 4, 'payable' => 'ird_remittance', 'reference' => 'TERMINAL-RECEIPT',
            'liability_line_id' => $candidate['id'], 'funding_line_id' => $candidate['funding_lines'][0]['id'],
        ];
        $this->postJson($path.'/payment-matches', $match + ['amount' => '56'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $payment = $this->postJson($path.'/payment-matches', $match + ['amount' => '10'])->assertCreated()->json('data.payments.0.id');
        $this->getJson($path.'/finance-payments'.$query)->assertOk()->assertJsonPath('data.0.available', '70.00')
            ->assertJsonPath('data.0.funding_lines.0.available', '45.00');
        $this->postJson($path.'/payments/'.$payment.'/remove-match', $scope + [
            'expected_version' => 5, 'reference' => 'TERMINAL-RECEIPT-CORRECTION', 'reason' => 'Correct the split',
        ])->assertOk();
    }

    private function postedPayroll(array $scope, int $actor, string $month, string $lastDay, bool $includeTaxFreeEmployee): PayrollPayRun
    {
        $period = PayrollPayPeriod::query()->create($scope + [
            'name' => $month.' tax run', 'cycle_type' => PayrollCycleType::Monthly, 'period_start' => $month.'-01',
            'period_end' => $month.'-'.$lastDay, 'payout_date' => $month.'-'.$lastDay, 'total_working_days' => 14,
        ]);
        $structure = PayrollSalaryStructure::query()->create($scope + [
            'code' => 'APIT-PROOF', 'name' => 'APIT payroll', 'cycle_type' => PayrollCycleType::Monthly, 'is_active' => true,
        ]);
        $cases = ['EMPLOYEE' => PayrollWithholdingBasis::CalendarMonth, 'EMPLOYER' => PayrollWithholdingBasis::EmployerCalendarMonth];
        if ($includeTaxFreeEmployee) {
            $cases['LOW'] = PayrollWithholdingBasis::CalendarMonth;
        }
        foreach ($cases as $payer => $basis) {
            $employee = app(EmployeeCreationService::class)->create(new CreateEmployeeData(
                tenantId: $scope['tenant_id'], organizationUnitId: $scope['organization_unit_id'], employeeNumber: $payer,
                firstName: $payer, displayName: $payer, joinedDate: $month.'-01', status: EmployeeStatus::Active,
            ));
            PayrollEmployeeSalaryAssignment::query()->create($scope + [
                'employee_id' => $employee->id, 'salary_structure_id' => $structure->id, 'base_salary' => '1000',
                'payment_method' => PayrollPaymentMethod::BankTransfer, 'effective_from' => $month.'-01', 'is_active' => true,
            ]);
            $table = PayrollTaxTable::query()->create($scope + [
                'code' => $payer, 'name' => $payer.' withholding', 'effective_year' => 2026, 'standard_personal_relief' => '0', 'is_active' => true,
            ]);
            $table->employeeOnly()->create(['tenant_id' => $scope['tenant_id']]);
            $table->effectiveDate()->create(['tenant_id' => $scope['tenant_id'], 'effective_from' => $month.'-01']);
            $table->calculationPolicy()->create([
                'tenant_id' => $scope['tenant_id'], 'withholding_basis' => $basis, 'taxable_pay_basis' => 'before_employee_contributions',
            ]);
            $table->brackets()->create(['tenant_id' => $scope['tenant_id'], 'bracket_order' => 1, 'threshold_from' => '0', 'rate_percentage' => '10'])
                ->fixedDeduction()->create(['tenant_id' => $scope['tenant_id'], 'amount' => $payer === 'LOW' ? '15000' : '0']);
            PayrollEmployeeWithholdingAssignment::query()->create($scope + [
                'employee_id' => $employee->id, 'tax_table_id' => $table->id, 'effective_from' => $month.'-01', 'assessment_reference' => 'Withholding test',
            ]);
        }

        $execution = app(PayRunExecutionService::class);
        $run = $execution->createPayRun($scope['tenant_id'], $period->id, $structure->id, userId: $actor, workspaceId: $scope['organization_unit_id']);
        $execution->calculatePayRun($run->id, $actor);
        $execution->approvePayRun($run->id, $actor);

        return $execution->payPayRun($run->id, $actor);
    }
}
