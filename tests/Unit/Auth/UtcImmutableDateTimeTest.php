<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Tests\Unit\Auth;

use Carbon\CarbonImmutable;
use DateTime;
use Modules\Auth\Models\AuthAuthorizationCodeModel;
use Modules\Auth\Models\AuthPlatformRefreshTokenModel;
use Tests\TestCase;

final class UtcImmutableDateTimeTest extends TestCase
{
    public function test_reads_an_existing_authorization_code_deadline_as_utc(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Colombo');

        try {
            $code = new AuthAuthorizationCodeModel;
            $code->setRawAttributes(['expires_at' => '2026-12-19 17:03:13'], true);

            self::assertSame('2026-12-19T17:03:13+00:00', $code->expires_at->format(DATE_ATOM));
            self::assertFalse($code->isDirty());
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function test_writes_an_offset_timestamp_as_utc_and_returns_an_immutable_value(): void
    {
        $rotation = new DateTime('2026-12-19T22:33:13+05:30');
        $token = new AuthPlatformRefreshTokenModel(['rotated_at' => $rotation, 'revoked_at' => null]);

        self::assertSame('2026-12-19 17:03:13', $token->getAttributes()['rotated_at']);
        self::assertInstanceOf(CarbonImmutable::class, $token->rotated_at);
        self::assertSame('2026-12-19T17:03:13+00:00', $token->rotated_at->format(DATE_ATOM));
        self::assertSame('2026-12-19T17:03:13.000000Z', $token->attributesToArray()['rotated_at']);
        self::assertNull($token->revoked_at);
        self::assertSame('2026-12-19T22:33:13+05:30', $rotation->format(DATE_ATOM));
    }
}
