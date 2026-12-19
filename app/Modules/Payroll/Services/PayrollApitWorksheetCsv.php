<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Carbon\CarbonImmutable;
use Closure;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class PayrollApitWorksheetCsv
{
    public static function date(?string $date): ?string
    {
        return $date === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')->format('m/d/Y');
    }

    public static function safeText(?string $text): bool
    {
        return $text === null || preg_match('/[\p{Cc}\p{Cf}]|^\s*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $text) === 0;
    }

    /** @param resource $output */
    public static function put($output, array $row): void
    {
        if (fputcsv($output, $row, ',', '"', '', "\r\n") === false) {
            throw new RuntimeException('Unable to write the APIT worksheet.');
        }
    }

    /** @param Closure(resource): void $write */
    public static function download(string $filename, Closure $write): StreamedResponse
    {
        $file = fopen('php://memory', 'w+b');
        if ($file === false) {
            throw new RuntimeException('Unable to prepare the APIT worksheet.');
        }

        try {
            $write($file);
            rewind($file);
        } catch (Throwable $failure) {
            fclose($file);
            throw $failure;
        }

        return response()->streamDownload(static function () use ($file): void {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
