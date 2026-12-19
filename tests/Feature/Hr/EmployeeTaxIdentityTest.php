<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Tests\Feature\Hr;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Modules\Core\Contracts\TenantAccessProvisionerInterface;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Services\HrAuthorizationService;
use Modules\Tenant\Models\TenantModel;
use Modules\User\Models\PermissionModel;
use Modules\User\Models\UserOrganizationUnitModel;
use Modules\User\Models\UserPermissionModel;
use Modules\User\Models\UserRoleModel;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantAuthenticationFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class EmployeeTaxIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_tax_identity_is_private_versioned_and_withdrawn_without_losing_evidence(): void
    {
        $tenantId = (int) TenantModel::query()->create([
            'uuid' => (string) Str::uuid(), 'code' => 'TAX-ID', 'name' => 'Tax identity test',
            'slug' => 'tax-identity-test', 'status' => 'active', 'status_changed_at' => now(), 'activated_at' => now(),
        ])->id;
        ActiveTenantSubscriptionFixture::create($tenantId);
        $workspace = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'code' => 'PAY', 'name' => 'Paying workspace']);
        $other = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'code' => 'OTHER', 'name' => 'Other workspace']);
        $reviewerEmail = 'tax-reviewer@example.test';
        $readerEmail = 'employee-reader@example.test';
        $reviewer = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => $reviewerEmail]);
        $reader = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => $readerEmail]);
        TenantAuthenticationFixture::provision($tenantId, $reviewer, $reviewerEmail);
        TenantAuthenticationFixture::provision($tenantId, $reader, $readerEmail);
        $employee = $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace, $other, $reviewer, $reader): HrEmployee {
            foreach ([[$workspace, $reviewer], [$other, $reviewer], [$workspace, $reader]] as [$unit, $user]) {
                UserOrganizationUnitModel::query()->create([
                    'tenant_id' => $tenantId, 'user_id' => $user, 'organization_unit_id' => $unit,
                    'status' => 'active', 'is_default' => $unit === $workspace, 'default_marker' => $unit === $workspace ? 'default' : null,
                ]);
            }
            $role = app(TenantAccessProvisionerInterface::class)->provision($tenantId);
            UserRoleModel::query()->create(['tenant_id' => $tenantId, 'user_id' => $reviewer, 'role_id' => $role['role_id']]);
            foreach ([HrAuthorizationService::VIEW_EMPLOYEES, HrAuthorizationService::UPDATE_EMPLOYEES] as $permission) {
                UserPermissionModel::query()->create([
                    'tenant_id' => $tenantId, 'user_id' => $reader,
                    'permission_id' => PermissionModel::query()->where('name', $permission)->sole()->id,
                ]);
            }

            return HrEmployee::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'employee_number' => 'TAX-002', 'code' => 'TAX-002',
                'first_name' => 'Staff member', 'display_name' => 'Example Staff', 'status' => EmployeeStatus::Terminated,
            ]);
        });
        $login = fn (string $email, int $unit) => $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $unit, 'identifier' => $email, 'password' => 'secret-password',
        ])->assertOk()->json('token');
        $reviewerToken = $login($reviewerEmail, $workspace);
        $otherToken = $login($reviewerEmail, $other);
        $readerToken = $login($readerEmail, $workspace);
        $path = '/api/v1/hr/employees/'.$employee->id;
        $base = $path.'/tax-identity';
        $this->withToken($reviewerToken);
        $this->getJson($base)->assertOk()->assertJsonPath('data', null);
        $unreviewed = [
            'expected_version' => 0, 'legal_name' => 'Verified Legal Name', 'tin' => '012345678',
            'identity_type' => 'nic', 'identity_number' => '901234567v', 'reviewed' => false, 'evidence_reference' => 'File TAX-CASE-1',
        ];
        $this->putJson($base, $unreviewed)->assertUnprocessable()->assertJsonValidationErrors('reviewed');
        $reviewed = array_replace($unreviewed, ['reviewed' => true]);
        $this->putJson($base, array_replace($reviewed, ['tin' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('tin');
        $this->putJson($base, array_replace($reviewed, ['tin' => null]) + ['tin_not_required_year' => 2026])
            ->assertUnprocessable()->assertJsonValidationErrors('tin_not_required_reference');
        $this->putJson($base, $reviewed + ['tin_not_required_year' => 2026, 'tin_not_required_reference' => 'Conflicting review'])
            ->assertUnprocessable()->assertJsonValidationErrors('tin');
        $this->putJson($base, array_replace($reviewed, ['tin' => '12345678', 'identity_number' => '12 V']))
            ->assertUnprocessable()->assertJsonValidationErrors(['tin', 'identity_number']);
        $this->withToken($otherToken)->getJson($base.'?organization_unit_id='.$workspace)->assertNotFound();
        $this->putJson($base, $reviewed + ['organization_unit_id' => $workspace])->assertNotFound();
        $this->withToken($readerToken)->getJson($path)->assertOk();
        $this->getJson($base)->assertForbidden();
        $this->getJson($base.'/history')->assertForbidden();
        $this->putJson($base, $reviewed)->assertForbidden();
        $this->withToken($reviewerToken)->putJson($base, $reviewed)->assertOk()
            ->assertJsonPath('data.status', 'reviewed')->assertJsonPath('data.row_version', 1)
            ->assertJsonPath('data.tin_last_four', '5678')->assertJsonPath('data.identity_last_four', '567V')
            ->assertDontSee('012345678')->assertDontSee('901234567V')->assertDontSee('Verified Legal Name')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->putJson($base, $reviewed)->assertConflict();
        $this->getJson($path)->assertOk()->assertJsonMissingPath('data.tax_identity_revisions');
        $this->putJson($base, array_replace($reviewed, [
            'expected_version' => 1, 'identity_type' => 'passport', 'identity_number' => 'b8005670', 'evidence_reference' => 'File TAX-CASE-2',
            'tin' => null, 'tin_not_required_year' => '2026', 'tin_not_required_reference' => 'Eligibility review TAX-26',
        ]))->assertOk()->assertJsonPath('data.row_version', 2)->assertJsonPath('data.identity_type', 'passport')
            ->assertJsonPath('data.tin_last_four', null)->assertJsonPath('data.tin_not_required_year', 2026)
            ->assertJsonMissingPath('data.tin_not_required_reference');
        $this->postJson($base.'/withdraw', ['expected_version' => 1, 'reason' => 'Correct identity'])->assertConflict();
        $this->postJson($base.'/withdraw', ['expected_version' => 2, 'reason' => 'Correct identity'])->assertOk()
            ->assertJsonPath('data.row_version', 3)->assertJsonPath('data.status', 'withdrawn')->assertJsonPath('data.tin_last_four', null);
        $this->postJson($base.'/withdraw', ['expected_version' => 3, 'reason' => 'Correct identity'])->assertConflict();
        $this->getJson($base)->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->getJson($base.'/history?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.withdrawal_reason', 'Correct identity')->assertJsonPath('data.1.evidence_reference', 'File TAX-CASE-2')
            ->assertJsonPath('data.1.tin_not_required_reference', 'Eligibility review TAX-26')
            ->assertJsonPath('data.1.identity_last_four', '5670')->assertDontSee('B8005670')->assertDontSee('012345678');
        $this->getJson($base.'/history?per_page=2&page=2')->assertOk()->assertJsonPath('data.0.identity_type', 'nic');

        $this->withTenantExecutionContext($tenantId, static function () use ($employee, $reviewer): void {
            $first = $employee->taxIdentityRevisions()->where('row_version', 1)->sole();
            self::assertSame($reviewer, (int) $first->reviewed_by);
            self::assertSame('012345678', $first->identity['tin']);
            self::assertSame('901234567V', $first->identity['identity_number']);
            self::assertStringNotContainsString('012345678', $first->getRawOriginal('identity'));
            self::assertArrayNotHasKey('identity', $first->toArray());
            $second = $employee->taxIdentityRevisions()->where('row_version', 2)->sole();
            self::assertNull($second->identity['tin']);
            self::assertSame(2026, $second->identity['tin_not_required_year']);
            self::assertStringNotContainsString('Eligibility review TAX-26', $second->getRawOriginal('identity'));
            $withdrawn = $employee->taxIdentityRevisions()->where('row_version', 3)->sole();
            self::assertSame('Correct identity', $withdrawn->withdrawal_reason);
            self::assertStringNotContainsString('Correct identity', $withdrawn->getRawOriginal('withdrawal_reason'));
            self::assertNull($withdrawn->identity);
            try {
                $first->delete();
                self::fail('Reviewed identity evidence must remain available.');
            } catch (LogicException $error) {
                self::assertSame('Employee tax identity revisions must be retained.', $error->getMessage());
            }
        });
    }
}
