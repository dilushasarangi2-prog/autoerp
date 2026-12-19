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
use Modules\Core\Contracts\PermissionCheckerInterface;
use Modules\Core\Contracts\TenantAccessProvisionerInterface;
use Modules\Finance\Database\Seeders\FinanceSeeder;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Models\FinanceAccountAssignment;
use Modules\Finance\Models\FinanceAccountRole;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Finance\Services\AccountRoleAssignmentService;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\OrganizationUnit\Models\OrganizationUnitLegalProfileModel;
use Modules\Payroll\Enums\TerminalBenefitAction;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Models\PayrollTerminalBenefitLetter;
use Modules\Payroll\Services\PayrollAuthorizationService;
use Modules\Payroll\Services\PayrollTerminalBenefitService;
use Modules\Tenant\Models\TenantModel;
use Modules\User\Models\UserOrganizationUnitModel;
use Modules\User\Models\UserRoleModel;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\CurrencyFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantAuthenticationFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class PayrollTerminalBenefitWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_terminal_benefit_lifecycle_preserves_evidence_and_balances_the_retention(): void
    {
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));
        $currency = CurrencyFixture::create(['code' => 'LKR', 'decimal_places' => 2]);
        $tenant = TenantModel::query()->create([
            'uuid' => (string) Str::uuid(),
            'code' => 'AUTOERP',
            'name' => 'Terminal benefit test',
            'slug' => 'terminal-benefit-test',
            'status' => 'active',
            'status_changed_at' => now(),
            'activated_at' => now(),
            'base_currency_id' => $currency,
        ]);
        $tenantId = (int) $tenant->id;
        ActiveTenantSubscriptionFixture::create($tenantId);

        $workspace = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'code' => 'PAY', 'name' => 'Paying workspace']);
        $other = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'code' => 'OTHER', 'name' => 'Other workspace']);
        $email = 'terminal-benefit@example.test';
        $actorId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => $email]);
        TenantAuthenticationFixture::provision($tenantId, $actorId, $email);
        [$employee, $otherEmployee] = $this->withTenantExecutionContext($tenantId, function () use ($workspace, $other, $actorId, $tenantId): array {
            UserOrganizationUnitModel::query()->create([
                'tenant_id' => $tenantId, 'user_id' => $actorId, 'organization_unit_id' => $workspace,
                'status' => 'active', 'is_default' => true, 'default_marker' => 'default',
            ]);
            UserOrganizationUnitModel::query()->create([
                'tenant_id' => $tenantId, 'user_id' => $actorId, 'organization_unit_id' => $other,
                'status' => 'active', 'is_default' => false,
            ]);
            $role = app(TenantAccessProvisionerInterface::class)->provision($tenantId);
            UserRoleModel::query()->create(['tenant_id' => $tenantId, 'user_id' => $actorId, 'role_id' => $role['role_id']]);

            return [
                $this->terminatedEmployee($tenantId, $workspace, 'TER-001'),
                $this->terminatedEmployee($tenantId, $other, 'TER-002'),
            ];
        });
        $token = $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $workspace, 'identifier' => $email, 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $this->withHeaders(['X-Tenant-Id' => (string) $tenantId, 'Authorization' => "Bearer {$token}"]);

        $endpoint = '/api/v1/payroll/terminal-benefits';
        $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
        $query = http_build_query($scope + ['search' => 'TER']);
        $this->getJson("{$endpoint}/employees?{$query}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee_number', 'TER-001');

        $award = $scope + [
            'employee_id' => $employee->id,
            'assessment_reference' => 'TER-REVIEW-26',
            'termination_date' => '2026-11-30',
            'retention_date' => '2026-12-15',
            'taxable_remuneration' => '1750000.01',
            'retiring_gratuity' => '5500000',
            'unapproved_compensation' => '50000',
            'commuted_pension' => null,
        ];
        $this->postJson($endpoint, array_replace($award, ['employee_id' => $otherEmployee->id]))->assertNotFound();
        $this->postJson($endpoint, array_replace($award, ['termination_date' => '2026-11-28']))
            ->assertUnprocessable()->assertJsonValidationErrors('termination_date');
        $saved = $this->postJson($endpoint, $award + ['retention_total' => '1'])
            ->assertCreated()->assertJsonPath('data.assessment.retention_total', '78000.00')->json('data');
        $path = $endpoint.'/'.$saved['id'];
        $this->postJson($endpoint, $award)->assertConflict();

        $transition = fn (string $action, int $version, array $fields = [], ?string $target = null) => $this->postJson(
            ($target ?? $path).'/'.$action, $scope + ['expected_version' => $version] + $fields,
        );
        $transition('post', 1, ['reference' => 'PAYOUT-26'])->assertConflict();
        $transition('approve', 1)->assertOk()->assertJsonPath('data.status', 'approved');
        $transition('approve', 1)->assertConflict();
        $transition('post', 2, ['reference' => 'PAYOUT-26'])->assertUnprocessable()->assertJsonValidationErrors('finance');
        $this->getJson($path.'?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('data.row_version', 2)->assertJsonCount(1, 'data.events');
        $this->verifyNonCashOnlyBenefit($endpoint, $scope);
        $this->withTenantExecutionContext($tenantId, fn () => $this->seed(FinanceSeeder::class));

        $posted = $transition('post', 2, ['reference' => 'PAYOUT-26'])->assertOk()
            ->assertJsonPath('data.status', 'posted')->assertJsonPath('data.events.1.reference', 'PAYOUT-26')->json('data');
        $posting = $posted['events'][1]['journal']['id'];
        $this->postJson('/api/v1/finance/journals/'.$posting.'/reverse', $scope + [
            'reversal_date' => '2026-12-18', 'reversal_reason' => 'Use the Payroll workflow',
        ])->assertUnprocessable()->assertJsonValidationErrors('journal');
        $transition('expiry', 3, ['business_date' => '2026-12-18', 'reference' => 'EXPIRY-REVIEW'])->assertUnprocessable();
        $direction = [
            'direction_received_date' => '2026-12-16', 'business_date' => '2026-12-18',
            'release_amount' => '28000', 'remit_amount' => '50000', 'reference' => 'IRD-DIR-26',
        ];
        $transition('direction', 3, array_replace($direction, ['release_amount' => '28000.01']))
            ->assertUnprocessable()->assertJsonValidationErrors('release_amount');
        $transition('direction', 3, $direction + ['direction_issued_date' => '2026-12-17'])
            ->assertUnprocessable()->assertJsonValidationErrors('direction_issued_date');
        [$heldAssignmentId, $heldAccountId] = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): array {
            $held = FinanceAccountRole::query()->where('code', FinanceAccountRoleCode::TerminalBenefitRetention)->sole()->assignments()->sole();
            $other = app(AccountRoleAssignmentService::class)->resolveByCode(
                $tenantId, $workspace, FinanceAccountRoleCode::GoodsReceivedNotInvoiced->value, '2026-12-18',
            );
            $original = $held->account_id;
            $held->forceFill(['account_id' => $other->id])->save();

            return [$held->id, $original];
        });
        $transition('direction', 3, $direction + ['direction_issued_date' => '2026-12-14'])
            ->assertUnprocessable()->assertJsonValidationErrors('finance');
        $this->getJson($path.'?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('data.row_version', 3)->assertJsonCount(2, 'data.events');
        $this->withTenantExecutionContext($tenantId, function () use ($heldAssignmentId, $heldAccountId): void {
            self::assertSame(1, FinanceJournalEntry::query()->where('source_type', 'payroll_terminal_benefit_event')->count());
            FinanceAccountAssignment::query()->findOrFail($heldAssignmentId)->forceFill(['account_id' => $heldAccountId])->save();
        });
        $resolved = $transition('direction', 3, $direction)->assertOk()
            ->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.events.2.release_amount', '28000.00')->json('data');
        $resolution = $resolved['events'][2]['journal']['id'];
        $transition('direction', 3, $direction)->assertConflict();
        $transition('reverse', 4, ['business_date' => '2026-12-18', 'reason' => 'Correction'])->assertConflict();
        $this->withTenantExecutionContext($tenantId, function () use ($posting, $resolution): void {
            $postedJournal = FinanceJournalEntry::query()->with('lines')->findOrFail($posting);
            $resolvedJournal = FinanceJournalEntry::query()->with('lines')->findOrFail($resolution);
            self::assertSame('5550000.000000', $postedJournal->total_debit);
            self::assertSame($postedJournal->total_debit, $postedJournal->total_credit);
            $heldCredit = $postedJournal->lines->sole('source_line_type', 'terminal_benefit_retention');
            $heldDebit = $resolvedJournal->lines->sole('source_line_type', 'terminal_benefit_retention');
            self::assertSame('78000.000000', $heldCredit->credit);
            self::assertSame($heldCredit->account_id, $heldDebit->account_id);
            self::assertSame($heldCredit->credit, $heldDebit->debit);
            self::assertSame('78000.000000', $resolvedJournal->total_credit);
        });
        $this->verifyDirectionIssueEvidence($endpoint, $scope, $other, $actorId, $resolved);
        $sharedLetterPath = $this->verifySignedLetters($path, $scope, $other, $employee->id, $token);
        $this->verifyScheduleEmployeeEvidence($endpoint, $path, $scope, $other, $employee->id, $saved['id']);

        $reversal = ['business_date' => '2026-12-18', 'reason' => 'Reviewed correction'];
        $transition('reverse_resolution', 5, $reversal)->assertOk()->assertJsonPath('data.status', 'posted');
        $expiryEmployee = $this->withTenantExecutionContext($tenantId, fn () => $this->terminatedEmployee($tenantId, $workspace, 'TER-003'));
        $expiryId = $this->postJson($endpoint, array_replace($award, ['employee_id' => $expiryEmployee->id, 'assessment_reference' => 'EXPIRY-CASE']))
            ->assertCreated()->json('data.id');
        $expiryPath = $endpoint.'/'.$expiryId;
        $transition('approve', 1, target: $expiryPath)->assertOk();
        $transition('post', 2, ['reference' => 'PAYOUT-27'], $expiryPath)->assertOk();
        $this->travelTo(CarbonImmutable::parse('2027-03-16 12:00:00', 'UTC'));
        // Tenant login tokens expire before the 90-day retention window.
        $token = $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $workspace, 'identifier' => $email, 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $this->withToken($token);
        $transition('expiry', 6, ['business_date' => '2027-03-16', 'reference' => 'EXPIRY-REVIEW'])->assertUnprocessable()
            ->assertJsonValidationErrors('reference');
        $transition('expiry', 3, ['business_date' => '2027-03-15', 'reference' => 'EXPIRY-REVIEW'], $expiryPath)->assertUnprocessable();
        $transition('expiry', 3, ['business_date' => '2027-03-16', 'reference' => 'EXPIRY-REVIEW'], $expiryPath)->assertOk()
            ->assertJsonPath('data.events.2.remit_amount', '78000.00')->assertJsonPath('data.events.2.release_amount', '0.00');
        $reversal['business_date'] = '2027-03-16';
        $transition('reverse', 6, $reversal)->assertOk()->assertJsonPath('data.status', 'reversed')
            ->assertJsonPath('data.assessment.retention_total', '78000.00')->assertJsonCount(5, 'data.events');
        $readerToken = $this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $other, 'identifier' => 'former.employee@terminal-benefits.test', 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $this->withToken($readerToken)->getJson($sharedLetterPath)->assertNotFound();
        $this->withToken($token);
        $this->getJson($path.'/schedule02-evidence?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('total', 2)->assertJsonPath('sources.token', null)->assertJsonPath('sources.status', null);
        $replacementId = $this->postJson($endpoint, $award)->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $replacementPath = $endpoint.'/'.$replacementId;
        $transition('approve', 1, target: $replacementPath)->assertOk();
        $transition('post', 2, ['reference' => 'PAYOUT-REPLACEMENT'], $replacementPath)->assertOk();

        $this->verifyCashPayments($endpoint, $expiryPath, $scope, $tenantId);
        $this->verifyFinanceMatches($endpoint, $expiryPath, $replacementPath, $scope, $tenantId);
        $this->verifyFundingReceipts($endpoint, $scope);
        $this->verifyPaymentChronology($endpoint, $scope);
        $this->verifyAnnualReviewScope($endpoint, $scope, $other, $actorId);
        $worksheet = $this->verifyScheduleWorksheet($endpoint, $scope, $actorId);
        $this->verifyCrossYearAwardPayment($endpoint, $scope);
        $this->verifyScheduleDuplicates($endpoint, $scope, $other, $actorId);

        $version = $this->getJson($replacementPath.'?'.http_build_query($scope))->assertOk()->json('data.row_version');
        $transition('direction', $version, $direction + ['direction_issued_date' => '2026-12-16'], $replacementPath)
            ->assertOk()->assertJsonPath('data.events.2.direction_evidence.issued_date', '2026-12-16')
            ->assertJsonPath('data.events.2.direction_evidence.actor_id', $actorId);

        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->withAnyArgs()
            ->andReturnUsing(static fn (int $user, int $tenant, string $permission): bool => $user === $actorId
                && $tenant === $tenantId && $permission === PayrollAuthorizationService::VIEW_PAYROLL);
        $this->getJson($worksheet)->assertForbidden();
    }

    private function verifyScheduleEmployeeEvidence(string $endpoint, string $benefitPath, array $scope, int $other, int $employee, int $benefit): void
    {
        $path = $benefitPath.'/schedule02-evidence';
        $query = '?'.http_build_query($scope);
        $identityPath = '/api/v1/hr/employees/'.$employee.'/tax-identity';
        $read = fn () => $this->getJson($path.$query)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $row = fn () => collect($this->getJson($endpoint.'/annual-review?'.http_build_query($scope + [
            'year' => 2026, 'view' => 'assessments', 'per_page' => 100,
        ]))->assertOk()->json('data'))->sole('id', $benefit);

        $this->getJson($path.'?'.http_build_query(array_replace($scope, ['organization_unit_id' => $other])))->assertNotFound();
        $read()->assertJsonPath('sources.status', 'missing')->assertJsonPath('sources.token', null)
            ->assertJsonPath('sources.employer.legal_name', 'Confirmed Terminal Benefit Employer');

        $review = $scope + ['expected_version' => 0, 'source_token' => str_repeat('a', 64), 'name_with_initials' => 'E. Example',
            'pay_sheet_serial' => '0007', 'service_from' => '2019-04-01', 'evidence_reference' => 'Pay sheet P7 and contract E7', 'reviewed' => true];
        $this->postJson($path, $review)->assertConflict();
        $identity = $scope + ['expected_version' => 0, 'legal_name' => 'Example Legal Employee', 'tin' => '012345678',
            'identity_type' => 'nic', 'identity_number' => '901234567V', 'reviewed' => true, 'evidence_reference' => 'HR checked identity documents'];
        $this->putJson($identityPath, $identity)->assertOk()->assertJsonPath('data.row_version', 1);
        $review['source_token'] = $read()->assertJsonPath('sources.employee_identity.identity_ending', '567V')
            ->assertJsonPath('sources.employee_identity.tin_ending', '5678')->assertDontSee('901234567V')->assertDontSee('012345678')->json('sources.token');
        $this->postJson($path, array_replace($review, ['service_from' => '2026-12-01', 'pay_sheet_serial' => 'TOO-LONG-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('pay_sheet_serial');
        $this->postJson($path, array_replace($review, ['service_from' => '2026-12-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('service_from');
        $this->postJson($benefitPath.'/employer-evidence', $scope + array_replace($this->employerInput(), [
            'expected_version' => 2, 'legal_name' => 'Confirmed Terminal Benefit Employer', 'evidence_reference' => 'Rechecked award record',
        ]))->assertCreated();
        $this->postJson($path, $review)->assertConflict();
        $review['source_token'] = $read()->json('sources.token');
        $this->postJson($path, $review)->assertCreated()->assertJsonPath('data.pay_sheet_serial', '0007')
            ->assertJsonPath('data.service_from', '2019-04-01')->assertJsonPath('data.row_version', 1)->assertDontSee('901234567V');
        $this->postJson($path, $review)->assertConflict();
        self::assertSame('current', $row()['schedule_employee_evidence']);
        self::assertSame(['award_cash_outstanding', 'tax_outstanding'], $row()['schedule_checks']);
        self::assertArrayNotHasKey('employee_identity', $row());

        $this->putJson($identityPath, array_replace($identity, ['expected_version' => 1, 'identity_type' => 'passport', 'identity_number' => 'P4Z8', 'tin' => null,
            'tin_not_required_year' => 2026, 'tin_not_required_reference' => 'Reviewed registration requirements',
        ]))->assertOk();
        $this->postJson($path, array_replace($review, ['expected_version' => 1]))->assertConflict();
        self::assertSame('stale', $row()['schedule_employee_evidence']);
        $token = $read()->assertJsonPath('sources.status', 'stale')->assertJsonPath('sources.employee_identity.identity_ending', null)
            ->assertJsonPath('sources.employee_identity.tin_exception_year', 2026)->assertDontSee('P4Z8')->json('sources.token');
        $this->postJson($path, array_replace($review, [
            'expected_version' => 1, 'source_token' => $token, 'service_from' => '2018-09-15', 'evidence_reference' => 'Corrected contract E7',
        ]))->assertCreated()->assertJsonPath('data.row_version', 2)->assertJsonPath('data.service_from', '2018-09-15');
        $this->postJson($identityPath.'/withdraw', $scope + ['expected_version' => 2, 'reason' => 'Confirm replacement identity'])->assertOk();
        $read()->assertJsonPath('total', 2)->assertJsonPath('sources.token', null)->assertJsonPath('sources.employee_identity', null)
            ->assertJsonPath('data.1.service_from', '2019-04-01')->assertJsonPath('data.1.employee_identity.identity_ending', '567V');
        self::assertSame('stale', $row()['schedule_employee_evidence']);
    }

    private function verifyScheduleDuplicates(string $endpoint, array $scope, int $other, int $actorId): void
    {
        $tenant = $scope['tenant_id'];
        $workspace = $scope['organization_unit_id'];
        $ids = $this->withTenantExecutionContext($tenant, function () use ($tenant, $workspace, $other, $actorId): array {
            $service = app(PayrollTerminalBenefitService::class);
            $ids = [];
            foreach ([
                ['DUP-A', $workspace, '123456789', 'Ab-01', '901234567V', '100456789'],
                ['DUP-B', $other, '123456789', 'aB-01', '901234567V', '100456789'],
                ['DUP-OTHER-PAYER', $workspace, '987654321', 'Ab-01', '901234567V', '100456789'],
                ['DUP-LEADING-ZERO', $workspace, '123456789', '0Ab-01', '920123456V', '123456781'],
            ] as [$reference, $branch, $employerTin, $serial, $nic, $employeeTin]) {
                $employee = $this->terminatedEmployee($tenant, $branch, $reference);
                $benefit = $service->create($tenant, $branch, $actorId, [
                    'employee_id' => $employee->id, 'assessment_reference' => $reference, 'termination_date' => '2026-11-30',
                    'retention_date' => '2026-12-15', 'taxable_remuneration' => '0', 'retirement_non_cash' => '500', 'non_cash_reference' => $reference,
                ]);
                $service->transition($tenant, $branch, $benefit->id, $actorId, TerminalBenefitAction::Approve, ['expected_version' => 1]);
                $service->transition($tenant, $branch, $benefit->id, $actorId, TerminalBenefitAction::Post, ['expected_version' => 2, 'reference' => $reference]);
                $payer = $benefit->employerRevisions()->create(['tenant_id' => $tenant, 'recorded_by' => $actorId, 'row_version' => 1,
                    'employer_tin' => $employerTin, 'employer' => ['legal_name' => 'Reviewed Employer', 'address' => 'Verified address', 'evidence_reference' => $reference]]);
                $identity = $employee->taxIdentityRevisions()->create(['tenant_id' => $tenant, 'organization_unit_id' => $branch, 'reviewed_by' => $actorId,
                    'row_version' => 1, 'identity' => ['identity_type' => 'nic', 'identity_number' => $nic, 'tin' => $employeeTin, 'legal_name' => 'Verified Employee '.$reference]]);
                $benefit->scheduleReviews()->create(['tenant_id' => $tenant, 'employer_revision_id' => $payer->id, 'identity_revision_id' => $identity->id,
                    'reviewed_by' => $actorId, 'row_version' => 1, 'service_from' => '2019-04-01',
                    'evidence' => ['name_with_initials' => 'E. Verified', 'pay_sheet_serial' => $serial, 'evidence_reference' => $reference]]);
                $ids[$reference] = $benefit->id;
            }

            return $ids;
        });

        $url = $endpoint.'/annual-review?'.http_build_query($scope + ['year' => 2026, 'view' => 'assessments', 'employer_assessment' => $ids['DUP-A'], 'per_page' => 1]);
        $checks = ['duplicate_pay_sheet', 'duplicate_nic', 'duplicate_tin'];
        $this->getJson($url)->assertOk()->assertJsonPath('coverage.awards_with_duplicate_fields', 2)->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.reference', 'DUP-A')->assertJsonPath('data.0.schedule_checks', $checks)
            ->assertDontSee('901234567V')->assertDontSee('100456789')->assertDontSee('Ab-01');
        $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('data.0.reference', 'DUP-B')->assertJsonPath('data.0.schedule_checks', $checks);
        $this->getJson($url.'&page=3')->assertOk()->assertJsonPath('data.0.reference', 'DUP-LEADING-ZERO')->assertJsonPath('data.0.schedule_checks', []);
        $this->postJson($endpoint.'/'.$ids['DUP-B'].'/reverse', array_replace($scope, ['organization_unit_id' => $other]) + [
            'expected_version' => 3, 'business_date' => '2027-03-16', 'reason' => 'Correct repeated award',
        ])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('coverage.awards_with_duplicate_fields', 0)->assertJsonPath('data.0.schedule_checks', []);
    }

    private function verifyScheduleWorksheet(string $endpoint, array $scope, int $actor): string
    {
        $tenant = $scope['tenant_id'];
        $branch = $scope['organization_unit_id'];
        $employee = $this->withTenantExecutionContext($tenant, function () use ($tenant, $branch): HrEmployee {
            $employee = $this->terminatedEmployee($tenant, $branch, 'TER-WORKSHEET');
            $employee->update(['resigned_date' => '2026-02-10']);

            return $employee;
        });
        $id = $this->postJson($endpoint, $scope + [
            'employee_id' => $employee->id, 'assessment_reference' => 'TER-WORKSHEET', 'termination_date' => '2026-02-10',
            'retention_date' => '2026-02-10', 'taxable_remuneration' => '1800000', 'retiring_gratuity' => '5500000',
            'retirement_non_cash' => '500', 'non_cash_reference' => 'WORKSHEET-NONCASH',
        ])->assertCreated()->json('data.id');
        $path = $endpoint.'/'.$id;
        $this->postJson($path.'/approve', $scope + ['expected_version' => 1])->assertOk();
        $this->postJson($path.'/post', $scope + ['expected_version' => 2, 'reference' => 'WORKSHEET-POST'])->assertOk();
        $url = $endpoint.'/annual-review/schedule02?'.http_build_query($scope + ['year' => 2025, 'employer_assessment' => $id]);
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('branches_confirmed');
        $download = $url.'&branches_confirmed=1';
        $this->getJson($download)->assertUnprocessable();
        $employer = '/api/v1/payroll/apit-annual-employers';
        $annualId = $this->postJson($employer, $scope + [
            'year' => 2025, 'tin' => '123456789', 'legal_name' => 'Worksheet Employer', 'evidence_reference' => 'Verified annual source',
            'expected_version' => 0, 'reviewed' => true,
        ])->assertCreated()->json('data.id');
        $annual = "$employer/$annualId/review/statement";
        $query = '?'.http_build_query($scope);
        $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.terminal.award_coverage_issue', true);
        $this->getJson($annual.'/worksheet'.$query.'&reconciled=1')->assertUnprocessable();

        $this->withTenantExecutionContext($tenant, function () use ($tenant, $branch, $actor, $employee, $id): void {
            $benefit = PayrollTerminalBenefit::query()->findOrFail($id);
            $payer = $benefit->employerRevisions()->create(['tenant_id' => $tenant, 'recorded_by' => $actor, 'row_version' => 1,
                'employer_tin' => '123456789', 'employer' => ['legal_name' => 'Worksheet Employer', 'address' => 'Verified address', 'evidence_reference' => 'Worksheet payer']]);
            $identity = $employee->taxIdentityRevisions()->create(['tenant_id' => $tenant, 'organization_unit_id' => $branch, 'reviewed_by' => $actor,
                'row_version' => 1, 'identity' => ['identity_type' => 'passport', 'identity_number' => 'PASS0042', 'tin' => '010023456', 'legal_name' => 'Verified Worksheet Employee']]);
            $benefit->scheduleReviews()->create(['tenant_id' => $tenant, 'employer_revision_id' => $payer->id, 'identity_revision_id' => $identity->id,
                'reviewed_by' => $actor, 'row_version' => 1, 'service_from' => '2019-04-01',
                'evidence' => ['name_with_initials' => 'E. Worksheet, Jr.', 'pay_sheet_serial' => '000007', 'evidence_reference' => 'Worksheet record']]);
        });
        $this->getJson($download)->assertUnprocessable()->assertJsonValidationErrors('employer_assessment')->assertSee('TER-WORKSHEET');
        $this->postJson($path.'/direction', $scope + [
            'expected_version' => 3, 'reference' => '0000000042', 'direction_issued_date' => '2026-03-11',
            'direction_received_date' => '2026-03-12', 'business_date' => '2026-03-13',
            'release_amount' => '1180', 'remit_amount' => '59000',
        ])->assertOk();
        $this->getJson($download)->assertUnprocessable()->assertJsonValidationErrors('employer_assessment');

        $bank = $this->getJson($endpoint.'/funding-accounts?'.http_build_query($scope + ['search' => 'Bank']))->assertOk()->json('data.0.id');
        foreach ([['award', '5439820'], ['employee_release', '1180'], ['ird_remittance', '59000']] as $offset => [$payable, $amount]) {
            $this->postJson($path.'/payments', $scope + [
                'expected_version' => 4 + $offset, 'payable' => $payable, 'payment_date' => $payable === 'award' ? '2026-02-16' : '2026-03-16',
                'amount' => $amount,
                'reference' => 'WORKSHEET-'.$payable, 'funding_account_id' => $bank,
            ])->assertCreated();
        }

        $csv = $this->getJson($download)->assertOk()->assertDownload('schedule-02-2025-2026-worksheet.csv')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();
        [$columns, $values] = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\r\n", trim($csv)));
        self::assertCount(15, $columns);
        self::assertSame(['Tax Deducted', 'Date of Payment', 'Employee NIC', 'Employee Passport No.', 'Employee TIN'], array_slice($columns, 10));
        self::assertSame(['000007', 'E. Worksheet, Jr.', '04/01/2019', '02/10/2026', '5500000.00', '500.00', '5500500.00',
            '60180.00', '0000000042', '03/11/2026', '59000.00', '03/16/2026', '', 'PASS0042', '010023456'], $values);
        $this->getJson($annual.$query)->assertOk()
            ->assertJsonPath('data.annual.E', ['employee_count' => 1, 'gross' => $values[6], 'tax_deducted' => $values[10]])
            ->assertJsonPath('data.annual.F', ['employee_count' => null, 'gross' => '5500500.00', 'tax_deducted' => '59000.00'])
            ->assertJsonPath('data.terminal.months.10', ['month' => '2026-02', 'gross' => '5500500.00', 'tax_deducted' => '0.00', 'recorded_remittance' => '0.00'])
            ->assertJsonPath('data.terminal.months.11', ['month' => '2026-03', 'gross' => '0.00', 'tax_deducted' => '59000.00', 'recorded_remittance' => '59000.00'])
            ->assertDontSee('PASS0042')->assertDontSee('010023456');
        $consolidated = $this->getJson($annual.'/worksheet'.$query.'&reconciled=1')->assertOk()
            ->assertDownload('apit-2025-2026-statement-reconciliation.csv')->streamedContent();
        self::assertStringContainsString('2026-02,0.00,0.00,0.00,0.00,5500500.00,0.00,0.00', $consolidated);
        self::assertStringContainsString('2026-03,0.00,0.00,0.00,0.00,0.00,59000.00,59000.00', $consolidated);
        self::assertStringContainsString('"F – Statement total",,5500500.00,59000.00', $consolidated);
        self::assertStringNotContainsString('PASS0042', $consolidated);

        $this->withTenantExecutionContext($tenant, fn () => $employee->taxIdentityRevisions()->create([
            'tenant_id' => $tenant, 'organization_unit_id' => $branch, 'reviewed_by' => $actor, 'row_version' => 2, 'identity' => null,
        ]));
        $this->getJson($download)->assertUnprocessable()->assertSee('Review the current Schedule 02 employee evidence.')->assertDontSee('PASS0042');
        $this->getJson($annual.$query)->assertOk()->assertJsonPath('data.terminal.unresolved_awards', 1)
            ->assertJsonPath('data.annual.E.employee_count', 0)->assertJsonPath('data.terminal.monthly_total.recorded_remittance', '59000.00');
        $this->getJson($annual.'/worksheet'.$query.'&reconciled=1')->assertUnprocessable();

        return $download;
    }

    private function verifySignedLetters(string $path, array $scope, int $other, int $employeeId, string $issuerToken): string
    {
        $tenant = $scope['tenant_id'];
        $disk = 'terminal_benefit_letters_'.config('database.default');
        Storage::fake($disk);
        config(['tenant.documents.disk' => $disk]);
        $letters = $path.'/letters';
        $portal = '/api/v1/payroll/my-tax-certificates/terminal-benefit-letters';
        $query = '?'.http_build_query($scope);
        $portalQuery = '?'.http_build_query(['tenant_id' => $tenant]);
        $email = 'former.employee@terminal-benefits.test';
        $reader = $this->withTenantExecutionContext($tenant, function () use ($scope, $tenant, $employeeId, $email, $other): int {
            OrganizationUnitLegalProfileModel::query()->updateOrCreate($scope, [
                'legal_name' => 'Current Workspace Employer', 'tin' => '199880000', 'address_line_1' => 'Current workspace address',
            ]);
            $account = TenantUserFixture::create(['tenant_id' => $tenant, 'email' => $email]);
            TenantAuthenticationFixture::provision($tenant, $account, $email);
            UserOrganizationUnitModel::query()->create([
                'tenant_id' => $tenant, 'user_id' => $account, 'organization_unit_id' => $other,
                'status' => 'active', 'is_default' => true, 'default_marker' => 'default',
            ]);
            HrEmployee::query()->findOrFail($employeeId)->update(['user_id' => $account]);

            return $account;
        });
        $readerToken = $this->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $other, 'identifier' => $email, 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $this->withToken($readerToken)->getJson($portal.$portalQuery)->assertOk()->assertJsonPath('total', 0);
        $this->getJson($letters.'?'.http_build_query(array_replace($scope, ['organization_unit_id' => $other])))->assertForbidden();
        $this->getJson($path.'/employer-evidence?'.http_build_query(array_replace($scope, ['organization_unit_id' => $other])))->assertForbidden();
        $this->withToken($issuerToken);

        $details = $scope + ['expected_version' => 5, 'service_from' => '2019-04-01', 'signed_on' => '2026-12-18'];
        $this->postJson($letters.'/prepare', array_replace($details, ['organization_unit_id' => $other]))->assertNotFound();
        $this->postJson($letters.'/prepare', $details)->assertUnprocessable()->assertJsonValidationErrors('employer');
        $payer = $this->employerInput();
        $this->postJson($path.'/employer-evidence', array_replace($scope, ['organization_unit_id' => $other]) + $payer)->assertNotFound();
        $this->postJson($path.'/employer-evidence', $scope + $payer)->assertCreated()->assertJsonPath('data.row_version', 1)
            ->assertJsonPath('data.tin_ending', '7766')->assertJsonMissingPath('data.tin')->assertJsonMissingPath('data.employer_tin');
        $this->postJson($path.'/employer-evidence', $scope + $payer)->assertConflict();
        $this->postJson($letters.'/prepare', $details)->assertUnprocessable()->assertJsonValidationErrors(['gratuity_basis', 'gratuity_uniform']);
        $details += ['gratuity_basis' => 'Last basic salary under scheme G1', 'gratuity_uniform' => 'no'];
        $this->postJson($letters.'/prepare', array_replace($details, ['signed_on' => '2026-12-17']))
            ->assertUnprocessable()->assertJsonValidationErrors('signed_on');
        $prepare = fn () => $this->postJson($letters.'/prepare', $details)->assertOk();
        $first = $prepare()->assertJsonPath('data.worksheet.employer.name', 'Terminal Benefit Employer')
            ->assertJsonPath('data.worksheet.awards.retiring_gratuity', '5500000')
            ->assertJsonMissingPath('data.worksheet.awards.commuted_pension')
            ->assertJsonPath('data.worksheet.award_descriptions.gratuity_uniform', 'no')
            ->assertJsonPath('data.worksheet.retained', '78000.00')
            ->assertJsonPath('data.worksheet.resolution.release_due', '28000.00')
            ->assertJsonPath('data.worksheet.resolution.remit_due', '50000.00')
            ->assertJsonPath('data.worksheet.resolution.direction_issued_on', '2026-12-14')
            ->assertJsonPath('data.worksheet.released', '0.00')->assertJsonPath('data.worksheet.remitted', '0.00')->json('data');
        $makePdf = static function (string $text): string {
            $pdf = new Dompdf;
            $pdf->loadHtml('<p>'.$text.'</p>');
            $pdf->render();

            return $pdf->output();
        };
        $upload = fn (array $prepared, string $pdf, array $overrides = []) => $this->post($letters, array_replace($details, $overrides) + [
            'fingerprint' => $prepared['fingerprint'], 'signed_and_checked' => '1',
            'letter' => UploadedFile::fake()->createWithContent('signed.pdf', $pdf),
        ], ['Accept' => 'application/json']);
        $firstPdf = $makePdf('Synthetic signed terminal benefit letter');
        $upload($first, $firstPdf, ['gratuity_basis' => 'Changed after signing'])->assertConflict();
        self::assertSame([], Storage::disk($disk)->allFiles());
        $firstId = $upload($first, $firstPdf)->assertCreated()->assertJsonMissingPath('data.evidence')->json('data.id');
        $this->withToken($readerToken)->getJson($portal.$portalQuery)->assertOk()->assertJsonPath('total', 0);
        $this->withToken($issuerToken)->getJson($letters.$query)->assertOk()->assertJsonPath('recipient.email', $email);
        $share = fn (int $letter, int $recipient) => $this->postJson($letters.'/'.$letter.'/share', $scope + ['expected_version' => 5, 'recipient_id' => $recipient]);
        $share($firstId, $reader + 999)->assertConflict();
        $share($firstId, $reader)->assertNoContent();
        $share($firstId, $reader)->assertNoContent();
        $oldPublication = $this->withToken($readerToken)->getJson($portal.$portalQuery)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonMissingPath('data.0.evidence')->json('data.0.id');
        $oldFile = $portal.'/'.$oldPublication.'/file'.$portalQuery;
        self::assertSame($firstPdf, $this->get($oldFile)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->streamedContent());
        $this->withToken($issuerToken)->getJson($oldFile)->assertNotFound();

        $second = $prepare()->assertJsonPath('data.replaces_id', $firstId)->json('data');
        $secondPdf = $makePdf('Corrected synthetic terminal benefit letter');
        $this->postJson($path.'/employer-evidence', $scope + array_replace($payer, [
            'expected_version' => 1, 'evidence_reference' => 'Corrected source confirmation', 'legal_name' => 'Confirmed Terminal Benefit Employer',
        ]))->assertCreated()->assertJsonPath('data.row_version', 2);
        $this->getJson($path.'/employer-evidence'.$query)->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.legal_name', 'Confirmed Terminal Benefit Employer')->assertJsonPath('data.1.legal_name', 'Terminal Benefit Employer');
        $this->getJson($letters.$query)->assertOk()->assertJsonPath('data.0.employer_changed', true);
        $share($firstId, $reader)->assertConflict();
        $this->withToken($readerToken)->getJson($portal.$portalQuery)->assertOk()->assertJsonPath('data.0.assessment_updated', true);
        $this->withToken($issuerToken);
        $upload($second, $secondPdf, ['replace' => '1'])->assertConflict();
        $second = $prepare()->assertJsonPath('data.worksheet.employer.name', 'Confirmed Terminal Benefit Employer')->json('data');
        $upload($second, $secondPdf)->assertUnprocessable()->assertJsonValidationErrors('replace');
        $secondId = $upload($second, $secondPdf, ['replace' => '1'])->assertCreated()->json('data.id');
        $upload($second, $secondPdf, ['replace' => '1'])->assertConflict();
        self::assertCount(2, Storage::disk($disk)->allFiles());
        $this->withToken($readerToken)->getJson($oldFile)->assertNotFound();
        $this->withToken($issuerToken);
        self::assertSame($firstPdf, $this->get($letters.'/'.$firstId.'/file'.$query)->assertOk()->streamedContent());
        $share($firstId, $reader)->assertConflict();
        $share($secondId, $reader)->assertNoContent();
        $publication = $this->withToken($readerToken)->getJson($portal.$portalQuery)->assertOk()->assertJsonPath('total', 1)->json('data.0.id');
        $newFile = $portal.'/'.$publication.'/file'.$portalQuery;
        self::assertSame($secondPdf, $this->get($newFile)->assertOk()->streamedContent());
        $this->withTenantExecutionContext($tenant, function () use ($employeeId, $reader, $firstId): void {
            $letter = PayrollTerminalBenefitLetter::query()->findOrFail($firstId);
            self::assertSame('78000.00', $letter->evidence['retained']);
            self::assertSame('Terminal Benefit Employer', $letter->evidence['employer']['name']);
            self::assertSame($reader, $letter->shares()->sole()->recipient_id);
            HrEmployee::query()->findOrFail($employeeId)->update(['user_id' => null]);
        });
        $this->getJson($newFile)->assertNotFound();
        $this->withTenantExecutionContext($tenant, fn () => HrEmployee::query()->findOrFail($employeeId)->update(['user_id' => $reader]));
        $this->withToken($issuerToken);

        return $newFile;
    }

    private function employerInput(): array
    {
        return ['expected_version' => 0, 'reviewed' => true, 'legal_name' => 'Terminal Benefit Employer',
            'tin' => '199887766', 'address' => 'Verified mailing address', 'evidence_reference' => 'Original award record'];
    }

    private function verifyDirectionIssueEvidence(string $endpoint, array $scope, int $other, int $actorId, array $resolved): void
    {
        $direction = $resolved['events'][2];
        $retrieve = fn (string $view) => $this->getJson($endpoint.'/annual-review?'.http_build_query($scope + [
            'year' => 2026, 'view' => $view,
        ]))->assertOk()->json('data');
        $months = $retrieve('months');
        $before = collect($retrieve('assessments'))->sole('id', $resolved['id']);
        self::assertNull($direction['direction_evidence']);
        self::assertNull($before['direction_issued_date']);
        self::assertSame('2026-12-16', $before['direction_received_date']);

        $base = $endpoint.'/'.$resolved['id'].'/directions/';
        $path = $base.$direction['id'].'/issue-evidence';
        $input = $scope + ['expected_version' => 4, 'direction_issued_date' => '2026-12-14'];
        $this->postJson($base.$resolved['events'][1]['id'].'/issue-evidence', $input)->assertNotFound();
        $this->postJson($path, array_replace($input, ['organization_unit_id' => $other]))->assertNotFound();
        $this->postJson($path, array_replace($input, ['expected_version' => 3]))->assertConflict();
        $this->postJson($path, array_replace($input, ['direction_issued_date' => '2026-12-17']))
            ->assertUnprocessable()->assertJsonValidationErrors('direction_issued_date');
        $completed = $this->postJson($path, $input)->assertCreated()
            ->assertJsonPath('data.row_version', 5)->assertJsonCount(3, 'data.events')
            ->assertJsonPath('data.events.2.direction_evidence.issued_date', '2026-12-14')
            ->assertJsonPath('data.events.2.direction_evidence.actor_id', $actorId)
            ->json('data');
        $this->postJson($path, array_replace($input, ['expected_version' => 5]))->assertConflict();
        self::assertSame($direction, array_replace($completed['events'][2], ['direction_evidence' => null]));
        self::assertSame($resolved['payment_balances'], $completed['payment_balances']);
        self::assertSame($months, $retrieve('months'));
        self::assertSame(
            array_replace($before, ['direction_issued_date' => '2026-12-14']),
            collect($retrieve('assessments'))->sole('id', $resolved['id']),
        );
    }

    private function verifyAnnualReviewScope(string $endpoint, array $scope, int $other, int $actorId): void
    {
        $tenantId = $scope['tenant_id'];
        $private = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'code' => 'PRIVATE', 'name' => 'Restricted workspace']);
        $query = $endpoint.'/annual-review?'.http_build_query($scope + ['year' => 2026]);
        $before = $this->getJson($query.'&view=months')->assertOk()->json('data.8.non_cash');
        $ids = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $other, $private, $actorId): array {
            $service = app(PayrollTerminalBenefitService::class);
            $ids = [];
            foreach ([$other => '500.00', $private => '700.00'] as $workspace => $amount) {
                $reference = 'REVIEW-SCOPE-'.$workspace;
                $employee = $this->terminatedEmployee($tenantId, $workspace, $reference);
                $benefit = $service->create($tenantId, $workspace, $actorId, [
                    'employee_id' => $employee->id, 'assessment_reference' => $reference,
                    'termination_date' => '2026-11-30', 'retention_date' => '2026-12-15',
                    'taxable_remuneration' => '0', 'retirement_non_cash' => $amount, 'non_cash_reference' => $reference,
                ]);
                $service->transition($tenantId, $workspace, $benefit->id, $actorId, TerminalBenefitAction::Approve, ['expected_version' => 1]);
                $service->transition($tenantId, $workspace, $benefit->id, $actorId, TerminalBenefitAction::Post, [
                    'expected_version' => 2, 'reference' => $reference,
                ]);
                $benefit->employerRevisions()->create(['tenant_id' => $tenantId, 'recorded_by' => $actorId, 'row_version' => 1,
                    'employer_tin' => '199887766', 'employer' => ['legal_name' => 'Terminal Benefit Employer', 'address' => 'Verified mailing address', 'evidence_reference' => $reference]]);
                $ids[$workspace] = $benefit->id;
            }

            return $ids;
        });
        $after = $this->getJson($query.'&view=months&workspace_ids[]='.$private)->assertOk()->json('data.8.non_cash');
        self::assertSame('500.00', bcsub($after, $before, 2));
        $rows = collect($this->getJson($query.'&view=assessments&per_page=100')->assertOk()->json('data'))->keyBy('reference');
        self::assertSame('Other workspace', $rows->get('REVIEW-SCOPE-'.$other)['workspace']);
        self::assertFalse($rows->has('REVIEW-SCOPE-'.$private));
        $focus = $query.'&view=assessments&per_page=100&employer_assessment=';
        $this->getJson($focus.$ids[$private])->assertNotFound();
        $download = $endpoint.'/annual-review/schedule02?'.http_build_query($scope + ['year' => 2026, 'branches_confirmed' => 1]);
        $this->getJson($download.'&employer_assessment='.$ids[$private])->assertNotFound();
        $this->getJson($download.'&employer_assessment='.$ids[$other])->assertUnprocessable()->assertJsonValidationErrors('employer_assessment');
        $monthly = $query.'&view=months&employer_assessment=';
        $this->getJson($monthly.$ids[$private])->assertNotFound();
        $this->getJson($monthly.$ids[$other])->assertOk()->assertJsonCount(12, 'data')
            ->assertJsonPath('coverage.confirmed_awards_outside_access', true)->assertJsonPath('coverage.awards_without_employer_review', true)
            ->assertJsonPath('coverage.tin_ending', '7766')->assertJsonPath('data.8.non_cash', '500.00')->assertDontSee('199887766');
        $review = $this->getJson($focus.$ids[$other])->assertOk()
            ->assertJsonPath('coverage.tin_ending', '7766')->assertJsonPath('coverage.confirmed_awards_outside_access', true)
            ->assertJsonPath('coverage.awards_without_employer_review', true)->json('data');
        self::assertContains('REVIEW-SCOPE-'.$other, array_column($review, 'reference'));
        self::assertNotContains('REVIEW-SCOPE-'.$private, array_column($review, 'reference'));
        self::assertNotContains('TER-CHRONOLOGY', array_column($review, 'reference'));
    }

    private function verifyCrossYearAwardPayment(string $endpoint, array $scope): void
    {
        $employee = $this->withTenantExecutionContext($scope['tenant_id'], function () use ($scope): HrEmployee {
            $employee = $this->terminatedEmployee($scope['tenant_id'], $scope['organization_unit_id'], 'TER-YEAR-BOUNDARY');
            $employee->update(['resigned_date' => '2026-03-31']);

            return $employee;
        });
        $id = $this->postJson($endpoint, $scope + [
            'employee_id' => $employee->id, 'assessment_reference' => 'TER-YEAR-BOUNDARY', 'termination_date' => '2026-03-31',
            'retention_date' => '2026-03-31', 'taxable_remuneration' => '0', 'exempt_cash' => '1000',
        ])->assertCreated()->json('data.id');
        $path = $endpoint.'/'.$id;
        $this->postJson($path.'/approve', $scope + ['expected_version' => 1])->assertOk();
        $this->postJson($path.'/post', $scope + ['expected_version' => 2, 'reference' => 'AWARD-2026-03'])->assertOk();
        $bank = $this->getJson($endpoint.'/funding-accounts?'.http_build_query($scope + ['search' => 'Bank']))->assertOk()->json('data.0.id');
        $payment = $this->postJson($path.'/payments', $scope + [
            'expected_version' => 3, 'payable' => 'award', 'payment_date' => '2026-04-01', 'amount' => '1000',
            'reference' => 'PAID-2026-04', 'funding_account_id' => $bank,
        ])->assertCreated()->json('data.payments.0.id');
        $assessments = fn (int $year): array => $this->getJson($endpoint.'/annual-review?'.http_build_query($scope + [
            'year' => $year, 'view' => 'assessments', 'per_page' => 100,
        ]))->assertOk()->json('data');
        foreach ([2025, 2026] as $year) {
            $award = collect($assessments($year))->sole('id', $id);
            self::assertTrue($award['award_spans_assessment_years']);
            self::assertSame(['2026-04-01'], $award['award_payment_dates']);
            self::assertSame([], $award['remittance_dates']);
        }
        $this->postJson($path.'/payments/'.$payment.'/reverse', $scope + [
            'expected_version' => 4, 'payment_date' => '2026-04-02', 'reference' => 'AWARD-CORRECTION', 'reason' => 'Correct recorded payment',
        ])->assertOk();
        self::assertFalse(collect($assessments(2026))->contains('id', $id));
        self::assertSame([], collect($assessments(2025))->sole('id', $id)['award_payment_dates']);
        $this->postJson($path.'/reverse', $scope + ['expected_version' => 5, 'business_date' => '2026-04-02', 'reason' => 'Replace corrected award'])->assertOk();

        $taxed = $this->postJson($endpoint, $scope + [
            'employee_id' => $employee->id, 'assessment_reference' => 'TER-TAX-YEAR-BOUNDARY', 'termination_date' => '2026-03-31',
            'retention_date' => '2026-03-31', 'taxable_remuneration' => '0', 'retiring_gratuity' => '5500000',
        ])->assertCreated()->json('data.id');
        $taxedPath = $endpoint.'/'.$taxed;
        $this->postJson($taxedPath.'/approve', $scope + ['expected_version' => 1])->assertOk();
        $this->postJson($taxedPath.'/post', $scope + ['expected_version' => 2, 'reference' => 'TAX-AWARD-2026-03'])->assertOk();
        self::assertContains('pending_direction', collect($assessments(2025))->sole('id', $taxed)['schedule_checks']);
        $this->postJson($taxedPath.'/direction', $scope + [
            'expected_version' => 3, 'direction_received_date' => '2026-04-01', 'business_date' => '2026-04-02',
            'direction_issued_date' => '2026-04-01', 'reference' => 'IRD-TERM', 'release_amount' => '1000', 'remit_amount' => '59000',
        ])->assertOk();
        $resolved = collect($assessments(2026))->sole('id', $taxed);
        self::assertSame([['action' => 'direction', 'date' => '2026-04-02']], $resolved['resolution_movements']);
        self::assertSame([], $resolved['remittance_dates']);
        $transfer = $scope + ['payable' => 'ird_remittance', 'funding_account_id' => $bank];
        $first = $this->postJson($taxedPath.'/payments', $transfer + [
            'expected_version' => 4, 'amount' => '30000', 'payment_date' => '2026-04-03', 'reference' => 'FIRST-APRIL-IRD',
        ])->assertCreated()->json('data.payments.0.id');
        $nextYear = collect($assessments(2026))->sole('id', $taxed);
        self::assertSame([], $nextYear['award_payment_dates']);
        self::assertSame(['2026-04-03'], $nextYear['remittance_dates']);
        self::assertContains('tax_outstanding', $nextYear['schedule_checks']);
        $second = $this->postJson($taxedPath.'/payments', $transfer + [
            'expected_version' => 5, 'amount' => '29000', 'payment_date' => '2026-04-04', 'reference' => 'SECOND-APRIL-IRD',
        ])->assertCreated()->json('data.payments.1.id');
        $release = $this->postJson($taxedPath.'/payments', array_replace($transfer, ['payable' => 'employee_release']) + [
            'expected_version' => 6, 'amount' => '1000', 'payment_date' => '2026-04-05', 'reference' => 'APRIL-RELEASE',
        ])->assertCreated()->json('data.payments.2.id');
        $originalYear = collect($assessments(2025))->sole('id', $taxed);
        self::assertSame(['2026-04-05'], $originalYear['employee_release_dates']);
        self::assertSame(['2026-04-03', '2026-04-04'], $originalYear['remittance_dates']);
        self::assertSame(['award_outside_year', 'remittance_outside_year', 'split_remittance', 'award_cash_outstanding'], $originalYear['schedule_checks']);

        $months = fn (int $year) => $this->getJson($endpoint.'/annual-review?'.http_build_query($scope + ['year' => $year, 'view' => 'months']))->assertOk();
        $months(2025)->assertJsonPath('data.11.ird_payable', '59000.00')->assertJsonPath('data.11.ird_remitted', '59000.00');
        $months(2026)->assertJsonPath('data.0.retained', '0.00')->assertJsonPath('data.0.ird_payable', '59000.00')
            ->assertJsonPath('data.0.ird_remitted', '59000.00')->assertJsonPath('data.0.employee_release', '1000.00');
        $payer = ['tin' => '123456798', 'legal_name' => 'Boundary Employer'];
        $this->postJson($taxedPath.'/employer-evidence', $scope + array_replace($this->employerInput(), $payer))->assertCreated();
        $employers = '/api/v1/payroll/apit-annual-employers';
        $annual = $this->postJson($employers, $scope + $payer + [
            'year' => 2026, 'expected_version' => 0, 'reviewed' => true, 'evidence_reference' => 'Boundary employer filing review',
        ])->assertCreated()->json('data.id');
        $statement = "$employers/$annual/review/statement?".http_build_query($scope);
        $this->getJson($statement)->assertOk()->assertJsonPath('data.terminal.unresolved_awards', 0)
            ->assertJsonPath('data.annual.E.employee_count', 0)
            ->assertJsonPath('data.terminal.months.0', ['month' => '2026-04', 'gross' => '0.00', 'tax_deducted' => '0.00', 'recorded_remittance' => '59000.00']);

        foreach ([$first, $second, $release] as $offset => $paymentId) {
            $this->postJson($taxedPath.'/payments/'.$paymentId.'/reverse', $scope + [
                'expected_version' => 7 + $offset, 'payment_date' => '2026-05-01',
                'reference' => 'MAY-REVERSE-'.$paymentId, 'reason' => 'Correct retained amounts',
            ])->assertOk();
        }
        $this->postJson($taxedPath.'/reverse_resolution', $scope + [
            'expected_version' => 10, 'business_date' => '2026-05-02', 'reason' => 'Correct the recorded direction',
        ])->assertOk();
        $months(2026)->assertJsonPath('data.0.ird_payable', '59000.00')->assertJsonPath('data.1.ird_payable', '-59000.00')
            ->assertJsonPath('data.1.ird_remitted', '-59000.00')->assertJsonPath('data.1.employee_release', '-1000.00');
        $this->getJson($statement)->assertOk()->assertJsonPath('data.terminal.months.0.recorded_remittance', '0.00')
            ->assertJsonPath('data.terminal.months.1.recorded_remittance', '0.00');
        $this->postJson($taxedPath.'/direction', $scope + [
            'expected_version' => 11, 'direction_received_date' => '2026-04-01', 'business_date' => '2026-05-03',
            'direction_issued_date' => '2026-04-01', 'reference' => 'IRD-TERM', 'release_amount' => '2000', 'remit_amount' => '58000',
        ])->assertOk();
        $months(2026)->assertJsonPath('data.1.ird_payable', '-1000.00')->assertJsonPath('data.1.ird_remitted', '-59000.00');
        self::assertSame([
            ['action' => 'direction', 'date' => '2026-04-02'],
            ['action' => 'reverse_resolution', 'date' => '2026-05-02'],
            ['action' => 'direction', 'date' => '2026-05-03'],
        ], collect($assessments(2026))->sole('id', $taxed)['resolution_movements']);
    }

    private function verifyPaymentChronology(string $endpoint, array $scope): void
    {
        $review = $endpoint.'/annual-review?'.http_build_query($scope + ['year' => 2026, 'view' => 'months']);
        $before = $this->getJson($review)->assertOk()->assertJsonCount(12, 'data')
            ->assertJsonPath('data.0.month', '2026-04')->assertJsonPath('data.11.month', '2027-03')->json('data');
        $employee = $this->withTenantExecutionContext($scope['tenant_id'], fn () => $this->terminatedEmployee(
            $scope['tenant_id'], $scope['organization_unit_id'], 'TER-CHRONOLOGY',
        ));
        $id = $this->postJson($endpoint, $scope + [
            'employee_id' => $employee->id, 'assessment_reference' => 'TER-CHRONOLOGY',
            'termination_date' => '2026-11-30', 'retention_date' => '2026-12-15',
            'taxable_remuneration' => '0', 'exempt_cash' => '1000',
        ])->assertCreated()->json('data.id');
        $path = $endpoint.'/'.$id;
        $this->postJson($path.'/approve', $scope + ['expected_version' => 1])->assertOk();
        $award = $this->postJson($path.'/post', $scope + ['expected_version' => 2, 'reference' => 'CHRONOLOGY-AWARD'])
            ->assertOk()->json('data.events.1.journal.id');
        $bank = $this->getJson($endpoint.'/funding-accounts?'.http_build_query($scope + ['search' => 'Bank']))->assertOk()->json('data.0.id');
        $payment = $scope + ['funding_account_id' => $bank, 'payable' => 'award'];
        $later = $this->postJson($path.'/payments', $payment + [
            'expected_version' => 3, 'payment_date' => '2026-12-18', 'amount' => '700', 'reference' => 'LATER-PAYMENT',
        ])->assertCreated()->json('data.payments.0.id');
        $earlier = $payment + ['expected_version' => 4, 'payment_date' => '2026-12-17', 'reference' => 'EARLIER-PAYMENT'];
        $this->postJson($path.'/payments', $earlier + ['amount' => '300.01'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $earlierId = $this->postJson($path.'/payments', $earlier + ['amount' => '300'])->assertCreated()
            ->assertJsonPath('data.payment_balances.0.outstanding', '0.00')->json('data.payments.0.id');
        $after = $this->getJson($review)->assertOk()->json('data.8.employee_cash');
        self::assertSame('1000.00', bcsub($after, $before[8]['employee_cash'], 2));

        $reverse = $scope + ['reason' => 'Confirm original transfer was reversed', 'expected_version' => 5, 'reference' => 'EARLIER-RETURN'];
        $this->postJson($path.'/payments/'.$earlierId.'/reverse', $reverse + ['payment_date' => '2026-12-16'])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_date');
        $this->postJson($path.'/payments/'.$earlierId.'/reverse', $reverse + ['payment_date' => '2026-12-17'])
            ->assertOk()->assertJsonPath('data.payment_balances.0.outstanding', '300.00');
        [$account, $currency] = $this->withTenantExecutionContext($scope['tenant_id'], function () use ($award): array {
            $journal = FinanceJournalEntry::query()->findOrFail($award);

            return [$journal->lines()->where('source_line_type', 'salaries_payable')->sole()->account_id, $journal->currency_id];
        });
        $journal = $this->postJson('/api/v1/finance/journals', $scope + [
            'journal_type' => 'payment', 'journal_date' => '2026-12-19', 'currency_id' => $currency,
            'lines' => [
                ['line_number' => 1, 'account_id' => $account, 'debit' => '300'],
                ['line_number' => 2, 'account_id' => $bank, 'credit' => '300'],
            ],
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/finance/journals/'.$journal['id'].'/post', $scope)->assertOk();
        $reference = 'MATCHED-WRONG-PAYEE';
        $matched = $this->postJson($path.'/payment-matches', $scope + [
            'expected_version' => 6, 'payable' => 'award', 'liability_line_id' => $journal['lines'][0]['id'],
            'amount' => '300', 'reference' => $reference,
        ])->assertCreated()->assertJsonPath('data.payment_balances.0.outstanding', '0.00')->json('data.payments');
        $matchedId = collect($matched)->sole('reference', $reference)['id'];
        $this->postJson($path.'/payments/'.$matchedId.'/remove-match', $scope + [
            'expected_version' => 7, 'reference' => 'CORRECT-PAYEE', 'reason' => 'Transfer belongs to a different award',
        ])->assertOk()->assertJsonPath('data.payment_balances.0.outstanding', '300.00');
        $this->postJson($path.'/payments/'.$later.'/reverse', array_replace($reverse, [
            'expected_version' => 8, 'payment_date' => '2026-12-18', 'reference' => 'LATER-RETURN',
        ]))->assertOk()->assertJsonPath('data.payment_balances.0.outstanding', '1000.00');
        $this->postJson($path.'/reverse', $scope + [
            'expected_version' => 9, 'business_date' => '2026-12-18', 'reason' => 'Correct the original award',
        ])->assertOk()->assertJsonPath('data.status', 'reversed')->assertJsonCount(6, 'data.payments');
        $this->getJson($review)->assertOk()->assertJsonPath('data', $before);
        $rows = $this->getJson($endpoint.'/annual-review?'.http_build_query($scope + ['year' => 2026, 'view' => 'assessments', 'per_page' => 100]))
            ->assertOk()->json('data');
        $row = collect($rows)->sole('reference', 'TER-CHRONOLOGY');
        self::assertSame('reversed', $row['status']);
        self::assertSame('1000.00', $row['gross_cash']);
        self::assertSame('0.00', $row['employee_cash_paid']);
        $this->getJson($endpoint.'/annual-review?'.http_build_query($scope + ['year' => 2025, 'view' => 'assessments']))
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($endpoint.'/annual-review?'.http_build_query($scope + ['year' => 2024, 'view' => 'months']))
            ->assertUnprocessable()->assertJsonValidationErrors('year');
    }

    private function verifyNonCashOnlyBenefit(string $endpoint, array $scope): void
    {
        $tenantId = $scope['tenant_id'];
        $employee = $this->withTenantExecutionContext($tenantId, fn () => $this->terminatedEmployee($tenantId, $scope['organization_unit_id'], 'TER-NC'));
        $input = $scope + [
            'employee_id' => $employee->id,
            'assessment_reference' => 'NONCASH-REVIEW',
            'termination_date' => '2026-11-30',
            'retention_date' => '2026-12-15',
            'taxable_remuneration' => '1600000',
            'retirement_non_cash' => '200000',
        ];
        $this->postJson($endpoint, $input)->assertUnprocessable()->assertJsonValidationErrors('non_cash_reference');
        $id = $this->postJson($endpoint, $input + ['non_cash_reference' => 'VALUATION-2026'])
            ->assertCreated()->assertJsonPath('data.assessment.retention_total', '0.00')
            ->assertJsonPath('data.direction_deadline', null)->json('data.id');
        $path = $endpoint.'/'.$id;
        $this->postJson($path.'/approve', $scope + ['expected_version' => 1])->assertOk();
        $evidence = $scope + ['expected_version' => 2, 'reference' => 'DELIVERY-2026'];
        $this->postJson($path.'/post', $evidence)->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.events.1.reference', 'DELIVERY-2026')
            ->assertJsonPath('data.events.1.journal', null)
            ->assertJsonCount(0, 'data.payment_balances');
        $this->postJson($path.'/post', $evidence)->assertConflict();
        $this->getJson($path.'/finance-payments?'.http_build_query($scope + ['payable' => 'award']))
            ->assertUnprocessable()->assertJsonValidationErrors('payable');
        $this->postJson($path.'/expiry', $scope + [
            'expected_version' => 3, 'business_date' => '2026-12-18', 'reference' => 'NO-RETENTION',
        ])->assertUnprocessable()->assertJsonValidationErrors('business_date');
        $reverse = $scope + ['expected_version' => 3, 'reason' => 'Correct the recorded delivery evidence'];
        $this->postJson($path.'/reverse', $reverse + ['business_date' => '2026-12-14'])
            ->assertUnprocessable()->assertJsonValidationErrors('business_date');
        $this->postJson($path.'/reverse', $reverse + ['business_date' => '2026-12-15'])
            ->assertOk()->assertJsonPath('data.status', 'reversed')->assertJsonCount(3, 'data.events')
            ->assertJsonPath('data.events.2.journal', null);

        $replacement = $this->postJson($endpoint, array_replace($input, [
            'assessment_reference' => 'NONCASH-FUNDING', 'taxable_remuneration' => '1600000.01',
            'non_cash_reference' => 'VALUATION-2026',
        ]))->assertCreated()->assertJsonPath('data.assessment.retention_shortfall', '72000.00')->json('data.id');
        $replacementPath = $endpoint.'/'.$replacement;
        $this->postJson($replacementPath.'/approve', $scope + ['expected_version' => 1])->assertOk();
        $this->postJson($replacementPath.'/post', $evidence)->assertUnprocessable()->assertJsonValidationErrors('finance');
        $this->getJson($replacementPath.'?'.http_build_query($scope))->assertOk()
            ->assertJsonPath('data.row_version', 2)->assertJsonCount(1, 'data.events');
        self::assertSame(0, $this->withTenantExecutionContext($tenantId, fn () => FinanceJournalEntry::query()->count()));
    }

    private function verifyFundingReceipts(string $endpoint, array $scope): void
    {
        $tenantId = $scope['tenant_id'];
        $workspaceId = $scope['organization_unit_id'];
        [$employee, $second, $clearing] = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspaceId): array {
            return [
                $this->terminatedEmployee($tenantId, $workspaceId, 'TER-FUND-001'),
                $this->terminatedEmployee($tenantId, $workspaceId, 'TER-FUND-002'),
                app(AccountRoleAssignmentService::class)->resolveByCode(
                    $tenantId, $workspaceId, FinanceAccountRoleCode::TerminalBenefitFunding->value, '2026-12-15',
                )->id,
            ];
        });
        $assessment = $scope + [
            'employee_id' => $employee->id, 'assessment_reference' => 'FUNDED-AWARD-26', 'non_cash_reference' => 'VALUED-ASSET-26',
            'termination_date' => '2026-11-30', 'retention_date' => '2026-12-15', 'taxable_remuneration' => '1700000',
            'other_retirement_cash' => '10000', 'retirement_non_cash' => '200000', 'exempt_cash' => '1000',
        ];
        $id = $this->postJson($endpoint, $assessment)->assertCreated()->assertJsonPath('data.assessment.retention_shortfall', '65600.00')->json('data.id');
        $other = $this->postJson($endpoint, array_replace($assessment, [
            'employee_id' => $second->id, 'assessment_reference' => 'OTHER-FUNDING',
        ]))->assertCreated()->json('data.id');
        $path = $endpoint.'/'.$id;
        $otherPath = $endpoint.'/'.$other;
        $this->postJson($path.'/approve', $scope + ['expected_version' => 1])->assertOk();
        $this->postJson($otherPath.'/approve', $scope + ['expected_version' => 1])->assertOk();
        $bank = $this->getJson($endpoint.'/funding-accounts?'.http_build_query($scope + ['search' => 'Bank']))->assertOk()->json('data.0.id');
        $receipt = $scope + [
            'journal_number' => 'SHORTFALL-26', 'journal_date' => '2026-12-15', 'journal_type' => 'general',
            'description' => 'Collected retention funding for FUNDED-AWARD-26',
            'lines' => [
                ['line_number' => 1, 'account_id' => $bank, 'debit' => '65600'],
                ['line_number' => 2, 'account_id' => $clearing, 'credit' => '65600'],
            ],
        ];
        $journalId = $this->postJson('/api/v1/finance/journals', $receipt)->assertCreated()->json('data.id');
        $late = $this->postJson('/api/v1/finance/journals', array_replace($receipt, [
            'journal_number' => 'SHORTFALL-LATE', 'journal_date' => '2026-12-16',
        ]))->assertCreated()->json('data.id');
        $post = $scope + ['expected_version' => 2, 'reference' => 'FUNDED-PAYOUT'];
        $this->postJson($path.'/post', $post + ['funding_journal_id' => $journalId])->assertUnprocessable()->assertJsonValidationErrors('funding_journal_id');
        $this->postJson($path.'/post-funded', $post + ['funding_journal_id' => $journalId])->assertUnprocessable()->assertJsonValidationErrors('funding_journal_id');
        $this->postJson('/api/v1/finance/journals/'.$journalId.'/post', $scope)->assertOk();
        $this->postJson('/api/v1/finance/journals/'.$late.'/post', $scope)->assertOk();
        $this->postJson($path.'/post-funded', $post + ['funding_journal_id' => $late])->assertUnprocessable()->assertJsonValidationErrors('funding_journal_id');
        $lookup = '/funding-receipts?'.http_build_query($scope + ['search' => 'SHORTFALL']);
        $this->getJson($path.$lookup)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $journalId);
        $post['funding_journal_id'] = $journalId;
        $postedId = $this->postJson($path.'/post-funded', $post)->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.events.1.funding_receipt.id', $journalId)
            ->assertJsonPath('data.payment_balances.0.outstanding', '1000.00')->json('data.events.1.journal.id');
        $this->withTenantExecutionContext($tenantId, function () use ($postedId, $clearing): void {
            $journal = FinanceJournalEntry::query()->with('lines')->findOrFail($postedId);
            self::assertSame('76600.000000', $journal->total_debit);
            self::assertSame($journal->total_debit, $journal->total_credit);
            self::assertSame($clearing, $journal->lines->sole('source_line_type', 'terminal_benefit_funding_receipt')->account_id);
            self::assertSame('75600.000000', $journal->lines->sole('source_line_type', 'terminal_benefit_retention')->credit);
        });
        $this->getJson($otherPath.$lookup)->assertOk()->assertJsonPath('data.0.available', '0.000000');
        $this->postJson($otherPath.'/post-funded', $post)->assertUnprocessable()->assertJsonValidationErrors('funding_journal_id');
        $reverseUrl = '/api/v1/finance/journals/'.$journalId.'/reverse';
        $reverse = $scope + ['reversal_reason' => 'Correct funding receipt'];
        $this->postJson($reverseUrl, $reverse + ['reversal_date' => '2026-12-18'])->assertUnprocessable()->assertJsonValidationErrors('journal');
        $this->postJson($path.'/reverse', $scope + ['expected_version' => 3, 'business_date' => '2026-12-18', 'reason' => 'Correct award'])
            ->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->postJson($otherPath.'/post-funded', $post)->assertUnprocessable()->assertJsonValidationErrors('funding_journal_id');
        $this->postJson($reverseUrl, $reverse + ['reversal_date' => '2026-12-17'])->assertUnprocessable()->assertJsonValidationErrors('journal');
        $this->postJson($reverseUrl, $reverse + ['reversal_date' => '2026-12-18'])->assertCreated();

        $this->verifyCombinedFundingReceipts($endpoint, $otherPath, $scope, $assessment, $receipt);
        $this->verifySharedFundingReceipt($endpoint, $scope, $assessment, $receipt);
    }

    private function verifyCombinedFundingReceipts(string $endpoint, string $path, array $scope, array $assessment, array $receipt): void
    {
        $ids = [];
        foreach (['COMBINE-A' => '25000.01', 'COMBINE-B' => '40599.99', 'COMBINE-EXCESS' => '40600.00'] as $number => $amount) {
            $journal = array_replace($receipt, ['journal_number' => $number]);
            $journal['lines'][0]['debit'] = $amount;
            $journal['lines'][1]['credit'] = $amount;
            $ids[$number] = $this->postJson('/api/v1/finance/journals', $journal)->assertCreated()->json('data.id');
            $this->postJson('/api/v1/finance/journals/'.$ids[$number].'/post', $scope)->assertOk();
        }
        [$first, $second, $excess] = array_values($ids);
        $lookup = '/funding-receipts?'.http_build_query($scope + ['search' => 'COMBINE']);
        $this->getJson($path.$lookup)->assertOk()->assertJsonCount(3, 'data');

        $post = $scope + ['expected_version' => 2, 'reference' => 'COMBINED-FUNDING'];
        $this->postJson($path.'/post-funded', $post + ['funding_journal_ids' => [$first, (string) $first]])
            ->assertUnprocessable()->assertJsonValidationErrors('funding_journal_ids.1');
        $this->postJson($path.'/post-funded', $post + ['funding_journal_id' => $first, 'funding_journal_ids' => [$first, $second]])
            ->assertUnprocessable()->assertJsonValidationErrors('funding_journal_id');
        $this->postJson($path.'/post-funded', $post + ['funding_journal_ids' => [$first]])
            ->assertUnprocessable()->assertJsonValidationErrors('funding_journal_ids');
        $this->postJson($path.'/post-funded', $post + ['funding_journal_ids' => [$first, $excess]])
            ->assertUnprocessable()->assertJsonValidationErrors('funding_journal_ids');
        $this->getJson($path.'?'.http_build_query($scope))->assertOk()->assertJsonPath('data.row_version', 2)->assertJsonCount(1, 'data.events');

        $funded = $post + ['funding_journal_ids' => [$second, $first]];
        $posted = $this->postJson($path.'/post-funded', $funded)->assertOk()
            ->assertJsonPath('data.status', 'posted')->assertJsonCount(2, 'data.events.1.funding_receipts')
            ->assertJsonPath('data.events.1.funding_receipts.0.id', $first)
            ->assertJsonPath('data.events.1.funding_receipts.1.id', $second)
            ->assertJsonPath('data.payment_balances.0.outstanding', '1000.00')->json('data.events.1.journal.id');
        $this->withTenantExecutionContext($scope['tenant_id'], function () use ($posted, $first, $second): void {
            $journal = FinanceJournalEntry::query()->with('lines')->findOrFail($posted);
            $credits = FinanceJournalEntry::query()->whereKey([$first, $second])->with('lines')->orderBy('id')->get()
                ->map(fn (FinanceJournalEntry $receipt) => $receipt->lines->sole('line_number', 2));
            $clearing = $journal->lines->where('source_line_type', 'terminal_benefit_funding_receipt')->values();
            self::assertSame('76600.000000', $journal->total_credit);
            self::assertSame($journal->total_credit, $journal->total_debit);
            self::assertSame($credits->pluck('id')->all(), $clearing->pluck('source_line_id')->all());
            self::assertSame($credits->pluck('credit')->all(), $clearing->pluck('debit')->all());
        });
        $replacement = $this->postJson($endpoint, array_replace($assessment, [
            'assessment_reference' => 'COMBINED-REPLACEMENT', 'retention_date' => '2026-12-18',
        ]))->assertCreated()->json('data.id');
        $replacementPath = $endpoint.'/'.$replacement;
        $this->postJson($replacementPath.'/approve', $scope + ['expected_version' => 1])->assertOk();
        $this->getJson($replacementPath.$lookup)->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $excess)->assertJsonPath('data.1.available', '0.000000')->assertJsonPath('data.2.available', '0.000000');
        $this->postJson($replacementPath.'/post-funded', $funded)->assertUnprocessable()->assertJsonValidationErrors('funding_journal_ids');

        $reverse = $scope + ['reversal_reason' => 'Correct collected receipt'];
        foreach ([$first, $second] as $id) {
            $this->postJson('/api/v1/finance/journals/'.$id.'/reverse', $reverse + ['reversal_date' => '2026-12-18'])
                ->assertUnprocessable()->assertJsonValidationErrors('journal');
        }
        $this->postJson($path.'/reverse', $scope + ['expected_version' => 3, 'business_date' => '2026-12-18', 'reason' => 'Correct award'])
            ->assertOk()->assertJsonPath('data.status', 'reversed')->assertJsonCount(2, 'data.events.1.funding_receipts');
        foreach ([$first, $second] as $id) {
            $this->postJson('/api/v1/finance/journals/'.$id.'/reverse', $reverse + ['reversal_date' => '2026-12-17'])
                ->assertUnprocessable()->assertJsonValidationErrors('journal');
        }
        $this->getJson($replacementPath.$lookup)->assertOk()->assertJsonCount(3, 'data');
        $this->postJson($replacementPath.'/post-funded', $funded)->assertOk()->assertJsonCount(2, 'data.events.1.funding_receipts');
    }

    private function verifySharedFundingReceipt(string $endpoint, array $scope, array $assessment, array $receipt): void
    {
        $paths = [];
        foreach (['EARLIER' => '2026-12-15', 'LATER' => '2026-12-18'] as $reference => $date) {
            $employee = $this->withTenantExecutionContext($scope['tenant_id'], fn () => $this->terminatedEmployee(
                $scope['tenant_id'], $scope['organization_unit_id'], 'TER-SHARED-'.$reference,
            ));
            $id = $this->postJson($endpoint, array_replace($assessment, [
                'employee_id' => $employee->id, 'assessment_reference' => 'SHARED-'.$reference, 'retention_date' => $date,
            ]))->assertCreated()->json('data.id');
            $paths[] = $endpoint.'/'.$id;
            $this->postJson($endpoint.'/'.$id.'/approve', $scope + ['expected_version' => 1])->assertOk();
        }
        [$earlier, $later] = $paths;
        $journalIds = [];
        foreach (['SHARED-RECEIPT' => '100000', 'SHARED-TOPUP' => '31200'] as $number => $amount) {
            $journal = array_replace($receipt, ['journal_number' => $number]);
            $journal['lines'][0]['debit'] = $amount;
            $journal['lines'][1]['credit'] = $amount;
            $id = $this->postJson('/api/v1/finance/journals', $journal)->assertCreated()->json('data.id');
            $journalIds[] = $id;
            $this->postJson('/api/v1/finance/journals/'.$id.'/post', $scope)->assertOk();
        }
        [$shared, $topUp] = $journalIds;
        $lookup = '/funding-receipts?'.http_build_query($scope + ['search' => 'SHARED-RECEIPT']);
        $post = $scope + ['expected_version' => 2, 'reference' => 'SHARED-RETENTION'];
        $whole = $post + ['funding_allocations' => [['journal_id' => $shared, 'amount' => '65600.00']]];
        $this->postJson($later.'/post-funded', $post + ['funding_allocations' => [['journal_id' => $shared, 'amount' => '-1']]])
            ->assertUnprocessable()->assertJsonValidationErrors('funding_allocations.0.amount');
        $this->postJson($later.'/post-funded', $whole)->assertOk()
            ->assertJsonPath('data.events.1.funding_receipts.0.total_credit', '100000.000000')
            ->assertJsonPath('data.events.1.funding_receipts.0.allocated_amount', '65600.000000');
        $this->getJson($earlier.$lookup)->assertOk()->assertJsonPath('data.0.available', '34400.000000');
        $this->postJson($earlier.'/post-funded', $whole)->assertUnprocessable()->assertJsonValidationErrors('funding_allocations');
        $split = $post + ['funding_allocations' => [
            ['journal_id' => $shared, 'amount' => '34400.00'],
            ['journal_id' => $topUp, 'amount' => '31200.00'],
        ]];
        $this->postJson($earlier.'/post-funded', $split)->assertOk()
            ->assertJsonPath('data.events.1.funding_receipts.0.allocated_amount', '34400.000000')
            ->assertJsonPath('data.events.1.funding_receipts.1.allocated_amount', '31200.000000');

        $reverse = $scope + ['expected_version' => 3, 'business_date' => '2026-12-18', 'reason' => 'Correct later award'];
        $this->postJson($later.'/reverse', $reverse)->assertOk();
        $this->getJson($earlier.$lookup)->assertOk()->assertJsonPath('data.0.available', '65600.000000');
        $reverseReceipt = '/api/v1/finance/journals/'.$shared.'/reverse';
        $this->postJson($reverseReceipt, $scope + ['reversal_date' => '2026-12-18', 'reversal_reason' => 'Correct receipt'])
            ->assertUnprocessable()->assertJsonValidationErrors('journal');
        $this->postJson($earlier.'/reverse', $reverse)->assertOk();
        $this->postJson($reverseReceipt, $scope + ['reversal_date' => '2026-12-17', 'reversal_reason' => 'Correct receipt'])
            ->assertUnprocessable()->assertJsonValidationErrors('journal');
        $this->postJson($reverseReceipt, $scope + ['reversal_date' => '2026-12-18', 'reversal_reason' => 'Correct receipt'])->assertCreated();
    }

    private function verifyFinanceMatches(string $endpoint, string $path, string $other, array $scope, int $tenantId): void
    {
        $bank = $this->getJson($endpoint.'/funding-accounts?'.http_build_query($scope + ['search' => 'Bank']))->assertOk()->json('data.0.id');
        $this->postJson($path.'/payments', $scope + [
            'expected_version' => 9, 'payable' => 'award', 'payment_date' => '2027-03-16',
            'amount' => '5440000', 'reference' => 'AWARD-LATE', 'funding_account_id' => $bank,
        ])->assertCreated()->assertJsonPath('data.payment_balances.0.outstanding', '32000.00');
        $award = $this->getJson($path.'?'.http_build_query($scope))->assertOk()->json('data.events.1.journal.id');
        [$salary, $expense, $currency] = $this->withTenantExecutionContext($tenantId, function () use ($award): array {
            $journal = FinanceJournalEntry::query()->with('lines')->findOrFail($award);

            return [
                $journal->lines->sole('source_line_type', 'salaries_payable')->account_id,
                $journal->lines->sole('source_line_type', 'salaries_expense')->account_id,
                $journal->currency_id,
            ];
        });
        $batchData = $scope + [
            'journal_date' => '2026-12-16', 'journal_type' => 'payment', 'currency_id' => $currency,
            'description' => 'Separately booked Finance batch',
            'lines' => [
                ['line_number' => 1, 'account_id' => $salary, 'debit' => '40000'],
                ['line_number' => 2, 'account_id' => $expense, 'debit' => '20000'],
                ['line_number' => 3, 'account_id' => $bank, 'credit' => '60000'],
            ],
        ];
        $batch = $this->postJson('/api/v1/finance/journals', $batchData)->assertCreated()->json('data');
        $finance = '/api/v1/finance/journals/'.$batch['id'];
        $this->postJson($finance.'/post', $scope)->assertOk();
        $query = http_build_query($scope + ['payable' => 'award', 'search' => $batch['journal_number']]);
        $candidate = $this->getJson($path.'/finance-payments?'.$query)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.available', '40000.00')->json('data.0');
        $match = $scope + [
            'expected_version' => 10, 'payable' => 'award', 'amount' => '30000',
            'reference' => 'REVIEW-MATCH-01', 'liability_line_id' => $candidate['id'],
        ];
        $this->postJson($path.'/payment-matches', array_replace($match, ['amount' => '35000']))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $journalCount = $this->withTenantExecutionContext($tenantId, fn () => FinanceJournalEntry::query()->count());
        $matched = $this->postJson($path.'/payment-matches', $match)->assertCreated()
            ->assertJsonPath('data.payment_balances.0.outstanding', '2000.00')->json('data');
        $matchedPayment = collect($matched['payments'])->sole('reference', 'REVIEW-MATCH-01');
        self::assertSame($batch['id'], $matchedPayment['finance_match']['journal']['id']);
        self::assertSame('2026-12-16', $matchedPayment['payment_date']);
        $this->getJson($other.'/finance-payments?'.$query)->assertOk()->assertJsonPath('data.0.available', '10000.00');
        $this->postJson($other.'/payment-matches', array_replace($match, ['expected_version' => 3, 'reference' => 'REVIEW-MATCH-02', 'amount' => '10001']))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $otherMatched = $this->postJson($other.'/payment-matches', array_replace($match, ['expected_version' => 3, 'reference' => 'REVIEW-MATCH-02', 'amount' => '10000']))
            ->assertCreated()->json('data.payments.0');
        $reversal = $scope + ['reversal_date' => '2027-03-16', 'reversal_reason' => 'Correct original Finance payment'];
        $this->postJson($finance.'/reverse', $reversal)->assertUnprocessable()->assertJsonValidationErrors('journal');
        $undo = $scope + ['expected_version' => 11, 'payment_date' => '2027-03-16', 'reference' => 'UNDO-01', 'reason' => 'Correct association'];
        $matchedPath = $path.'/payments/'.$matchedPayment['id'];
        $this->postJson($matchedPath.'/reverse', $undo)->assertConflict();
        $this->postJson($matchedPath.'/remove-match', $undo)->assertOk()->assertJsonPath('data.payment_balances.0.outstanding', '32000.00');
        $this->postJson($finance.'/reverse', $reversal)->assertUnprocessable()->assertJsonValidationErrors('journal');
        $corrected = $this->postJson($path.'/payment-matches', array_replace($match, ['expected_version' => 12, 'amount' => '25000']))
            ->assertCreated()->assertJsonPath('data.payment_balances.0.outstanding', '7000.00')->json('data');
        $correctedPayment = collect($corrected['payments'])->sole('amount', '25000.00');
        $this->postJson($path.'/payments/'.$correctedPayment['id'].'/remove-match', array_replace($undo, ['expected_version' => 13]))->assertOk();
        $this->postJson($other.'/payments/'.$otherMatched['id'].'/remove-match', array_replace($undo, ['expected_version' => 4]))->assertOk();
        self::assertSame($journalCount, $this->withTenantExecutionContext($tenantId, fn () => FinanceJournalEntry::query()->count()));
        $this->postJson($finance.'/reverse', $reversal)->assertCreated();
        $this->getJson($path.'/finance-payments?'.$query)->assertOk()->assertJsonCount(0, 'data');

        $today = $this->postJson('/api/v1/finance/journals', array_replace($batchData, ['journal_date' => '2027-03-16']))
            ->assertCreated()->json('data');
        $this->postJson('/api/v1/finance/journals/'.$today['id'].'/post', $scope)->assertOk();
        $sameDayQuery = http_build_query($scope + ['payable' => 'award', 'search' => $today['journal_number']]);
        $this->getJson($path.'/finance-payments?'.$sameDayQuery)->assertOk()->assertJsonPath('data.0.journal_date', '2027-03-16');

        $cash = $this->getJson($endpoint.'/funding-accounts?'.http_build_query($scope + ['search' => 'Cash']))
            ->assertOk()->json('data.0.id');
        $split = $this->postJson('/api/v1/finance/journals', array_replace($batchData, [
            'journal_date' => '2027-03-16',
            'lines' => [
                ['line_number' => 1, 'account_id' => $salary, 'debit' => '38000'],
                ['line_number' => 2, 'account_id' => $salary, 'debit' => '22000'],
                ['line_number' => 3, 'account_id' => $bank, 'credit' => '24000'],
                ['line_number' => 4, 'account_id' => $cash, 'credit' => '26000'],
                ['line_number' => 5, 'account_id' => $expense, 'credit' => '10000'],
            ],
        ]))->assertCreated()->json('data');
        $this->postJson('/api/v1/finance/journals/'.$split['id'].'/post', $scope)->assertOk();
        $this->verifySplitFunding($path, $other, $scope, $tenantId, $split, $today);
    }

    private function verifySplitFunding(string $path, string $other, array $scope, int $tenantId, array $split, array $unrelated): void
    {
        $query = http_build_query($scope + ['payable' => 'award', 'search' => $split['journal_number']]);
        $rows = $this->getJson($path.'/finance-payments?'.$query)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonCount(2, 'data.0.funding_lines')->assertJsonPath('data.0.funding_account', null)->json('data');
        [$firstDebit, $secondDebit] = $rows;
        self::assertSame([1, 2], array_column($rows, 'line_number'));
        [$bank, $cash] = $firstDebit['funding_lines'];
        $this->assertSame(['24000.00', '26000.00'], array_column($secondDebit['funding_lines'], 'available'));
        $match = $scope + [
            'expected_version' => 14, 'payable' => 'award', 'liability_line_id' => $firstDebit['id'],
            'amount' => '20000', 'reference' => 'SPLIT-BATCH-REF',
        ];
        $this->postJson($path.'/payment-matches', $match)->assertUnprocessable()->assertJsonValidationErrors('funding_line_id');
        $this->postJson($path.'/payment-matches', $match + ['funding_line_id' => $split['lines'][4]['id']])
            ->assertUnprocessable()->assertJsonValidationErrors('funding_line_id');
        $this->postJson($path.'/payment-matches', $match + ['funding_line_id' => $unrelated['lines'][2]['id']])
            ->assertUnprocessable()->assertJsonValidationErrors('funding_line_id');
        $journalCount = $this->withTenantExecutionContext($tenantId, fn () => FinanceJournalEntry::query()->count());
        $primary = $this->postJson($path.'/payment-matches', $match + ['funding_line_id' => $bank['id']])->assertCreated()
            ->assertJsonPath('data.payment_balances.0.outstanding', '12000.00')->json('data');
        $primaryPayment = collect($primary['payments'])->sole('reference', 'SPLIT-BATCH-REF');
        self::assertSame(3, $primaryPayment['finance_match']['funding_line']['line_number']);

        $this->getJson($other.'/finance-payments?'.$query)->assertOk()->assertJsonPath('data.0.available', '18000.00')
            ->assertJsonPath('data.1.available', '22000.00')->assertJsonPath('data.1.funding_lines.0.available', '4000.00');
        $otherMatch = array_replace($match, ['liability_line_id' => $secondDebit['id'], 'expected_version' => 5, 'amount' => '4001']);
        $this->postJson($other.'/payment-matches', $otherMatch + ['funding_line_id' => $bank['id']])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $bankMatch = $this->postJson($other.'/payment-matches', array_replace($otherMatch, ['amount' => '4000']) + ['funding_line_id' => $bank['id']])
            ->assertCreated()->json('data');
        $bankPayment = collect($bankMatch['payments'])->sole('amount', '4000.00');

        $this->postJson($path.'/payment-matches', array_replace($match, ['expected_version' => 15, 'amount' => '12000']) + ['funding_line_id' => $cash['id']])
            ->assertCreated()->assertJsonPath('data.payment_balances.0.outstanding', '0.00');
        $this->postJson($other.'/payment-matches', array_replace($otherMatch, ['expected_version' => 6, 'amount' => '14000']) + ['funding_line_id' => $cash['id']])
            ->assertCreated();
        $this->getJson($other.'/finance-payments?'.$query)->assertOk()
            ->assertJsonPath('data.0.funding_lines.0.available', '0.00')->assertJsonPath('data.1.funding_lines.1.available', '0.00');

        $this->postJson($other.'/payments/'.$bankPayment['id'].'/remove-match', $scope + [
            'expected_version' => 7, 'reference' => 'SPLIT-REV-01', 'reason' => 'Correct the bank allocation',
        ])->assertOk();
        $this->getJson($other.'/finance-payments?'.$query)->assertOk()
            ->assertJsonPath('data.0.available', '6000.00')->assertJsonPath('data.1.available', '8000.00')
            ->assertJsonPath('data.0.funding_lines.0.available', '4000.00')->assertJsonPath('data.0.funding_lines.1.available', '0.00');
        self::assertSame($journalCount, $this->withTenantExecutionContext($tenantId, fn () => FinanceJournalEntry::query()->count()));
    }

    private function verifyCashPayments(string $endpoint, string $path, array $scope, int $tenantId): void
    {
        $query = http_build_query($scope + ['search' => 'Bank']);
        $bank = $this->getJson("{$endpoint}/funding-accounts?{$query}")->assertOk()->json('data.0.id');
        self::assertNotNull($bank);
        $url = $path.'/payments';
        $payment = $scope + [
            'expected_version' => 4, 'payable' => 'ird_remittance', 'payment_date' => '2027-03-16',
            'amount' => '30000', 'reference' => 'IR-TRANSFER-01', 'funding_account_id' => $bank,
        ];
        $this->postJson($url, array_replace($payment, ['payable' => 'employee_release']))
            ->assertUnprocessable()->assertJsonValidationErrors('payable');
        $this->postJson($url, array_replace($payment, ['payment_date' => '2027-03-15']))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_date');
        $this->postJson($url, array_replace($payment, ['funding_account_id' => 999999]))
            ->assertUnprocessable()->assertJsonValidationErrors('funding_account_id');
        $first = $this->postJson($url, $payment)->assertCreated()->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.payment_balances.1.outstanding', '48000.00')->json('data.payments.0');
        $this->postJson($url, $payment)->assertConflict();
        $payment['expected_version'] = 5;
        $this->postJson($url, $payment)->assertConflict();
        $this->postJson($url, array_replace($payment, ['reference' => 'IR-TRANSFER-02', 'amount' => '48000.01']))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $second = $this->postJson($url, array_replace($payment, ['reference' => 'IR-TRANSFER-02', 'amount' => '48000']))
            ->assertCreated()->assertJsonPath('data.payment_balances.1.outstanding', '0.00')->json('data');
        $this->postJson($path.'/employer-evidence', $scope + $this->employerInput())->assertCreated();
        $this->postJson($path.'/letters/prepare', $scope + [
            'expected_version' => 6, 'service_from' => '2019-04-01', 'signed_on' => '2027-03-16',
            'gratuity_basis' => 'Reviewed basic salary', 'gratuity_uniform' => 'yes',
        ])->assertOk()->assertJsonPath('data.worksheet.retained', '78000.00')
            ->assertJsonPath('data.worksheet.remitted', '78000.00')->assertJsonPath('data.worksheet.released', '0.00');
        $annual = $endpoint.'/annual-review?'.http_build_query($scope + ['year' => 2026, 'view' => 'months']);
        $this->getJson($annual)->assertOk()
            ->assertJsonPath('data.11.ird_remitted', '78000.00')->assertJsonPath('data.11.employee_cash', '0.00');
        $secondPayment = $second['payments'][1];
        $resolution = $second['events'][2]['journal']['id'];
        $this->withTenantExecutionContext($tenantId, function () use ($bank, $resolution, $first, $secondPayment): void {
            $liability = FinanceJournalEntry::query()->findOrFail($resolution)->lines()->where('source_line_type', 'withholding_payable')->sole();
            foreach ([$first, $secondPayment] as $record) {
                $journal = FinanceJournalEntry::query()->with('lines')->findOrFail($record['journal']['id']);
                $debit = $journal->lines->sole('line_number', 1);
                $credit = $journal->lines->sole('line_number', 2);
                self::assertSame($liability->id, $debit->source_line_id);
                self::assertSame($liability->account_id, $debit->account_id);
                self::assertSame($bank, $credit->account_id);
                self::assertSame($debit->debit, $credit->credit);
                self::assertSame($record['amount'].'0000', $credit->credit);
            }
        });

        $this->postJson($path.'/reverse_resolution', $scope + ['expected_version' => 6, 'business_date' => '2027-03-16', 'reason' => 'Correction'])->assertConflict();
        $reverse = $scope + [
            'expected_version' => 6, 'payment_date' => '2027-03-16', 'reference' => 'IR-CORRECTION-02', 'reason' => 'Reverse the recorded transfer',
        ];
        $reverseUrl = $url.'/'.$secondPayment['id'].'/reverse';
        $this->postJson($reverseUrl, $reverse)->assertOk()
            ->assertJsonPath('data.payments.2.reversal_of_id', $secondPayment['id'])
            ->assertJsonPath('data.payment_balances.1.outstanding', '48000.00');
        $this->postJson($reverseUrl, array_replace($reverse, ['expected_version' => 7]))->assertConflict();
        $this->postJson($url.'/'.$first['id'].'/reverse', array_replace($reverse, ['expected_version' => 7, 'reference' => 'IR-CORRECTION-01']))
            ->assertOk()->assertJsonPath('data.payment_balances.1.outstanding', '78000.00');
        $this->postJson($path.'/reverse_resolution', $scope + ['expected_version' => 8, 'business_date' => '2027-03-16', 'reason' => 'Correction'])
            ->assertOk()->assertJsonCount(1, 'data.payment_balances');
        $this->getJson($annual)->assertOk()->assertJsonPath('data.11.ird_remitted', '0.00');
    }

    private function terminatedEmployee(int $tenantId, int $workspaceId, string $number): HrEmployee
    {
        return HrEmployee::query()->create([
            'tenant_id' => $tenantId, 'organization_unit_id' => $workspaceId, 'employee_number' => $number,
            'code' => $number, 'first_name' => 'Example', 'last_name' => 'Employee', 'display_name' => 'Example '.$number,
            'status' => EmployeeStatus::Terminated, 'joined_date' => '2019-04-01', 'resigned_date' => '2026-11-30',
        ]);
    }
}
