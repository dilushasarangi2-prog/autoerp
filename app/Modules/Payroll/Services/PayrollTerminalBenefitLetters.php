<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Contracts\TenantPrivateFileServiceInterface;
use Modules\Payroll\Enums\TerminalBenefitStatus;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Models\PayrollTerminalBenefitLetter;
use Modules\Payroll\Models\PayrollTerminalBenefitLetterShare;
use Modules\Tenant\Models\TenantModel;
use Modules\User\Constants\UserStatus;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final class PayrollTerminalBenefitLetters
{
    public const MAX_PDF_KB = 5120;

    public function __construct(
        private readonly PayrollTerminalBenefitLetterEvidence $evidence,
        private readonly PayrollTaxDocumentRecipient $recipients,
        private readonly TenantPrivateFileServiceInterface $files,
    ) {}

    public function prepare(int $tenant, int $workspace, int $benefitId, array $details): array
    {
        return DB::transaction(function () use ($tenant, $workspace, $benefitId, $details): array {
            $benefit = $this->lockAssessment($tenant, $workspace, $benefitId, $details['expected_version']);

            return $this->worksheet($benefit, $details);
        }, attempts: 3);
    }

    public function record(int $tenant, int $workspace, int $benefitId, int $actor, array $details, UploadedFile $pdf): PayrollTerminalBenefitLetter
    {
        try {
            $stored = $this->files->storeFile($tenant, 'payroll/terminal-benefit-letters', $pdf->getPathname(), $pdf->getClientOriginalName(),
                ['application/pdf'], self::MAX_PDF_KB * 1024);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['letter' => $exception->getMessage()]);
        }

        try {
            return DB::transaction(function () use ($tenant, $workspace, $benefitId, $actor, $details, $stored): PayrollTerminalBenefitLetter {
                TenantModel::query()->lockForUpdate()->findOrFail($tenant, ['id']);
                $benefit = $this->lockAssessment($tenant, $workspace, $benefitId, $details['expected_version']);
                $review = $this->worksheet($benefit, $details);
                if (! hash_equals($review['fingerprint'], $details['fingerprint'])) {
                    throw new ConflictHttpException('The evidence changed. Prepare a new worksheet before recording the signed letter.');
                }
                if ($review['replaces_id'] !== null && ! isset($details['replace'])) {
                    throw ValidationException::withMessages(['replace' => 'Confirm that the new letter supersedes the current signed letter.']);
                }
                if (PayrollTerminalBenefitLetter::query()->forTenant($tenant)->where('file_checksum', $stored['checksum_sha256'])->exists()) {
                    throw new ConflictHttpException('This signed PDF is already recorded.');
                }

                return $benefit->letters()->create([
                    'tenant_id' => $tenant,
                    'issued_by' => $actor,
                    'replaces_id' => $review['replaces_id'],
                    'number' => 'TBL-'.Str::ulid(),
                    'benefit_version' => $benefit->row_version,
                    'signed_on' => $details['signed_on'],
                    'evidence' => $review['worksheet'],
                    'file_key' => $stored['object_key'],
                    'file_checksum' => $stored['checksum_sha256'],
                ])->refresh();
            }, attempts: 3);
        } catch (Throwable $failure) {
            $this->files->discardUnreferenced($tenant, $stored['object_key'], 'Terminal benefit letter recording failed.');

            throw $failure;
        }
    }

    public function share(int $tenant, int $workspace, int $benefitId, int $letterId, int $actor, int $recipient, int $version): void
    {
        DB::transaction(function () use ($tenant, $workspace, $benefitId, $letterId, $actor, $recipient, $version): void {
            $benefit = $this->lockAssessment($tenant, $workspace, $benefitId, $version);
            $employee = $this->recipients->employee($tenant, $recipient, lock: true);
            if ($employee?->id !== $benefit->employee_id) {
                throw new ConflictHttpException('The employee’s linked sign-in account changed or is unavailable. Refresh the assessment.');
            }
            $letter = $benefit->letters()->findOrFail($letterId);
            if ($benefit->status === TerminalBenefitStatus::Reversed || $letter->replacement()->exists()) {
                throw new ConflictHttpException('This letter is superseded or its assessment was reversed.');
            }
            if ($letter->employerChanged($benefit->employerEvidence()->first())) {
                throw new ConflictHttpException('The reviewed paying employer changed. Record a corrected signed letter before sharing.');
            }

            $letter->shares()->firstOrCreate(['recipient_id' => $recipient], ['tenant_id' => $tenant, 'shared_by' => $actor]);
        }, attempts: 3);
    }

    public function recipient(PayrollTerminalBenefit $benefit): ?array
    {
        $employee = $benefit->employee()->with('user:id,email,status')->first(['id', 'user_id']);
        if ($employee?->user === null || $this->recipients->employee($benefit->tenant_id, $employee->user_id)?->id !== $employee->id) {
            return null;
        }

        return $employee->user->only(['id', 'email']);
    }

    public function sharedWith(int $tenant, int $recipient): Builder
    {
        $employee = $this->recipients->employee($tenant, $recipient);

        return PayrollTerminalBenefitLetterShare::query()->forTenant($tenant)->where('recipient_id', $recipient)
            ->whereHas('letter', fn (Builder $letters) => $letters->whereDoesntHave('replacement')
                ->whereHas('benefit', fn (Builder $benefits) => $benefits->where('employee_id', $employee?->id)
                    ->whereIn('status', [TerminalBenefitStatus::Posted, TerminalBenefitStatus::Resolved])
                    ->whereHas('employee', fn (Builder $employees) => $employees->where('user_id', $recipient)
                        ->whereRelation('user', 'status', UserStatus::ACTIVE))));
    }

    public function download(PayrollTerminalBenefitLetter $letter): StreamedResponse
    {
        $stream = $this->files->readStream($letter->tenant_id, $letter->file_key);

        return response()->streamDownload(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $letter->number.'.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function lockAssessment(int $tenant, int $workspace, int $id, int $version): PayrollTerminalBenefit
    {
        $benefit = PayrollTerminalBenefit::query()->inWorkspace($tenant, $workspace)->lockForUpdate()->findOrFail($id);
        if ($benefit->row_version !== $version) {
            throw new ConflictHttpException('The assessment changed. Refresh it before continuing with the letter.');
        }

        return $benefit;
    }

    private function worksheet(PayrollTerminalBenefit $benefit, array $details): array
    {
        $evidence = $this->evidence->forSigning($benefit, $details);
        $previous = $benefit->letters()->latest('id')->first(['id', 'number', 'signed_on']);
        if ($previous !== null && $details['signed_on'] < $previous->signed_on->toDateString()) {
            throw ValidationException::withMessages(['signed_on' => 'A replacement cannot be signed before the previous letter.']);
        }

        return [
            'worksheet' => $evidence,
            'replaces_id' => $previous?->id,
            'replaces_number' => $previous?->number,
            'fingerprint' => hash_hmac('sha256', json_encode([
                $benefit->tenant_id, $benefit->id, $benefit->row_version, $previous?->id, $evidence,
            ], JSON_THROW_ON_ERROR), (string) config('app.key')),
        ];
    }
}
