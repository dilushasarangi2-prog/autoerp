<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\DTOs;

final readonly class DeviceLogSyncResult
{
    /**
     * @param  list<RawBiometricPunchData>  $punches
     * @param  array{total: int, processed: int, duplicates: int, unmapped: int, failed: int, invalid_times?: int}|null  $ingestionStats
     */
    public function __construct(
        public bool $isSuccess,
        public array $punches = [],
        public ?string $nextCursor = null,
        public int $fetchedCount = 0,
        public ?string $errorMessage = null,
        public ?array $ingestionStats = null,
        public int $rejectedCount = 0,
    ) {}

    /**
     * @param  list<RawBiometricPunchData>  $punches
     * @param  array{total: int, processed: int, duplicates: int, unmapped: int, failed: int, invalid_times?: int}|null  $ingestionStats
     */
    public static function success(array $punches, ?string $nextCursor = null, ?array $ingestionStats = null, int $rejectedCount = 0): self
    {
        return new self(
            isSuccess: true,
            punches: $punches,
            nextCursor: $nextCursor,
            fetchedCount: count($punches),
            ingestionStats: $ingestionStats,
            rejectedCount: $rejectedCount,
        );
    }

    public static function failure(string $errorMessage): self
    {
        return new self(
            isSuccess: false,
            errorMessage: $errorMessage,
        );
    }
}
