<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Tests\Feature\Auth;

use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auth\Models\AuthAccessTokenModel;
use Modules\Auth\Models\AuthPlatformAccessTokenModel;
use Modules\Auth\Services\Credentials\PasswordCredentialService;
use Modules\Configuration\Models\OrganizationUnitConfigurationValue;
use Modules\Tenant\Constants\TenantStatus;
use Modules\User\Constants\PlatformOperatorStatus;
use Modules\User\Constants\UserOrganizationUnitStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantAuthenticationFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class AuthLoginFlowTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Valid-Test-Password-2026!';

    private ?string $originalTimezone = null;

    /** @return array<string, array{string}> */
    public static function clockTimezones(): array
    {
        return ['UTC' => ['UTC'], 'positive offset' => ['Asia/Colombo'], 'negative offset' => ['America/New_York']];
    }

    #[DataProvider('clockTimezones')]
    public function test_tenant_login_returns_complete_session_and_supports_me_and_logout(string $timezone): void
    {
        $this->useApplicationTimezone($timezone);
        $tenantId = $this->createActiveTenant('AUTH-TENANT');
        ActiveTenantSubscriptionFixture::create($tenantId);
        $organizationUnitId = OrganizationUnitFixture::create([
            'tenant_id' => $tenantId,
            'name' => 'Main organization',
            'code' => 'MAIN',
        ]);
        $workspaceTimezone = 'Australia/Lord_Howe';
        $this->withTenantExecutionContext($tenantId, static fn () => OrganizationUnitConfigurationValue::query()->create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $organizationUnitId,
            'key' => 'localization.timezone',
            'definition_version' => 1,
            'value' => json_encode($workspaceTimezone, JSON_THROW_ON_ERROR),
            'value_type' => 'string',
        ]));
        $email = 'tenant-auth@example.test';
        $userId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'first_name' => 'Tenant',
            'last_name' => 'Administrator',
            'email' => $email,
            'password' => self::PASSWORD,
            'status' => 'active',
        ]);
        $now = now();
        DB::table('user_organization_units')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $organizationUnitId,
            'user_id' => $userId,
            'status' => UserOrganizationUnitStatus::ACTIVE,
            'is_default' => true,
            'default_marker' => UserOrganizationUnitStatus::DEFAULT_MARKER,
            'row_version' => 1,
            'created_by_user_id' => null,
            'updated_by_user_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        TenantAuthenticationFixture::provision($tenantId, $userId, $email);

        $login = $this->withHeader('X-Tenant-Id', (string) $tenantId)
            ->postJson('/api/v1/auth/login', [
                'identifier' => $email,
                'password' => self::PASSWORD,
                'organization_unit_id' => $organizationUnitId,
                'device_name' => 'PHPUnit tenant client',
            ])
            ->assertOk()
            ->assertJsonPath('user.email', $email)
            ->assertJsonPath('tenant.id', $tenantId)
            ->assertJsonPath('organization_unit.id', $organizationUnitId)
            ->assertJsonPath('organization_unit.timezone', $workspaceTimezone)
            ->assertJsonPath('is_platform_operator', false);

        $token = trim((string) $login->json('token'));
        self::assertNotSame('', $token);
        $recordedExpiry = $this->withTenantExecutionContext($tenantId, static fn () => AuthAccessTokenModel::query()
            ->where('user_id', $userId)->firstOrFail()->expires_at);
        self::assertSame((new DateTimeImmutable($login->json('token_expires_at')))->getTimestamp(), $recordedExpiry->getTimestamp());
        $this->assertDatabaseHas('auth_sessions', [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'organization_unit_id' => $organizationUnitId,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('auth_login_attempts', [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'was_successful' => true,
        ]);

        $this->withToken($token)
            ->withHeader('X-Tenant-Id', (string) $tenantId)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('organization_unit.timezone', $workspaceTimezone)
            ->assertJsonPath('user.email', $email);

        $this->withToken($token)
            ->withHeader('X-Tenant-Id', (string) $tenantId)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->assertDatabaseHas('auth_sessions', [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'status' => 'revoked',
        ]);
    }

    #[DataProvider('clockTimezones')]
    public function test_platform_login_returns_complete_session_and_supports_me_and_logout(string $timezone): void
    {
        $this->useApplicationTimezone($timezone);
        $now = now();
        $email = 'platform-auth@example.test';
        $operatorId = (int) DB::table('platform_operators')->insertGetId([
            'row_version' => 1,
            'first_name' => 'Platform',
            'last_name' => 'Administrator',
            'email' => $email,
            'status' => PlatformOperatorStatus::ACTIVE,
            'credentials_ready_at' => $now,
            'activated_at' => $now,
            'deactivated_at' => null,
            'created_by_operator_id' => null,
            'updated_by_operator_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->app->make(PasswordCredentialService::class)->provision($operatorId, self::PASSWORD);

        $login = $this->postJson('/api/v1/platform/auth/login', [
            'email' => $email,
            'password' => self::PASSWORD,
            'device_name' => 'PHPUnit platform client',
        ])
            ->assertOk()
            ->assertJsonPath('user.email', $email)
            ->assertJsonPath('tenant', null)
            ->assertJsonPath('organization_unit', null)
            ->assertJsonPath('is_platform_operator', true);

        $token = trim((string) $login->json('token'));
        self::assertNotSame('', $token);
        $recordedExpiry = AuthPlatformAccessTokenModel::query()->where('platform_operator_id', $operatorId)->firstOrFail()->expires_at;
        self::assertSame((new DateTimeImmutable($login->json('token_expires_at')))->getTimestamp(), $recordedExpiry->getTimestamp());
        $this->assertDatabaseHas('auth_platform_sessions', [
            'platform_operator_id' => $operatorId,
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('auth_platform_login_attempts', [
            'platform_operator_id' => $operatorId,
            'was_successful' => true,
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/platform/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', $email)
            ->assertJsonPath('is_platform_operator', true);

        $this->withToken($token)
            ->postJson('/api/v1/platform/auth/logout')
            ->assertOk();

        $this->assertDatabaseHas('auth_platform_sessions', [
            'platform_operator_id' => $operatorId,
            'status' => 'revoked',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->originalTimezone !== null) {
            date_default_timezone_set($this->originalTimezone);
        }
        parent::tearDown();
    }

    private function useApplicationTimezone(string $timezone): void
    {
        $this->originalTimezone = date_default_timezone_get();
        config(['app.timezone' => $timezone]);
        date_default_timezone_set($timezone);
    }

    private function createActiveTenant(string $code): int
    {
        $now = now();

        return (int) DB::table('tenants')->insertGetId([
            'row_version' => 1,
            'uuid' => (string) Str::uuid(),
            'code' => $code,
            'name' => 'Authentication test tenant',
            'slug' => strtolower($code),
            'logo_object_key' => null,
            'logo_mime_type' => null,
            'logo_size_bytes' => null,
            'base_currency_id' => null,
            'status' => TenantStatus::ACTIVE,
            'status_reason' => 'Authentication integration test.',
            'status_changed_at' => $now,
            'activated_at' => $now,
            'suspended_at' => null,
            'archived_at' => null,
            'created_by' => null,
            'updated_by' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
