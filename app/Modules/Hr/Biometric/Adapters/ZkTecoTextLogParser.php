<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Biometric\Adapters;

use Modules\Hr\DTOs\DeviceLogSyncResult;
use Modules\Hr\DTOs\RawBiometricPunchData;
use Modules\Hr\Enums\BiometricPunchState;
use Modules\Hr\Enums\BiometricVerifyMethod;

final class ZkTecoTextLogParser
{
    public static function parse(string $content): DeviceLogSyncResult
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        $punches = [];
        $rejected = 0;
        $lines = preg_split('/\r\n|\n|\r/', $content, flags: PREG_SPLIT_NO_EMPTY);
        foreach ($lines ?: [] as $line) {
            $line = trim($line, " \r\n");
            if (trim($line) === '') {
                continue;
            }

            $fields = str_contains($line, "\t") ? explode("\t", $line) : str_getcsv($line, escape: '');
            $pin = trim($fields[0] ?? '');
            $timestamp = trim($fields[1] ?? '');
            if (strcasecmp($pin, 'PIN') === 0 && in_array(strtolower($timestamp), ['time', 'timestamp'], true)) {
                continue;
            }

            $time = RawBiometricPunchData::parseTimestamp($timestamp);
            $state = trim($fields[2] ?? '0');
            $verify = trim($fields[3] ?? '1');
            if ($pin === '' || strlen($pin) > 64 || $time === null || ! mb_check_encoding($line, 'UTF-8')
                || ($state !== '' && ! ctype_digit($state)) || ($verify !== '' && ! ctype_digit($verify))) {
                $rejected++;

                continue;
            }

            $punches[] = new RawBiometricPunchData(
                biometricUserId: $pin,
                punchTime: $time,
                punchState: match ($state === '' ? null : (int) $state) {
                    0 => BiometricPunchState::CheckIn,
                    1 => BiometricPunchState::CheckOut,
                    2 => BiometricPunchState::BreakOut,
                    3 => BiometricPunchState::BreakIn,
                    4 => BiometricPunchState::OvertimeIn,
                    5 => BiometricPunchState::OvertimeOut,
                    default => BiometricPunchState::Auto,
                },
                verifyMethod: match ((int) $verify) {
                    1 => BiometricVerifyMethod::Fingerprint,
                    2 => BiometricVerifyMethod::Password,
                    4 => BiometricVerifyMethod::Card,
                    15 => BiometricVerifyMethod::Face,
                    default => BiometricVerifyMethod::Unknown,
                },
                workCode: isset($fields[4]) ? trim($fields[4]) : null,
                rawPayload: $line,
            );
        }

        return DeviceLogSyncResult::success($punches, rejectedCount: $rejected);
    }
}
