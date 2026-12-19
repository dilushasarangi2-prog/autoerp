<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\OrganizationUnit\Contracts\OrganizationUnitLegalProfileReaderInterface;
use Modules\Payroll\Enums\ApitEmployerEvidenceSource;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Models\PayrollPayRunEmployerRevision;
use Modules\Payroll\Models\PayrollPayslip;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollPayRunEmployerEvidence
{
    public function __construct(
        private readonly OrganizationUnitLegalProfileReaderInterface $profiles,
        private readonly TimezoneResolverInterface $timezones,
    ) {}

    public function capture(PayrollPayRun $run, string $payoutDate, int $actor): void
    {
        if ($run->organization_unit_id === null) {
            return;
        }

        $profile = $this->profiles->find($run->tenant_id, $run->organization_unit_id);
        if ($profile === null || ! self::validTin($profile->tin) || trim($profile->legalName) === '' || trim($profile->address) === '') {
            return;
        }

        $this->append($run, $payoutDate, $actor, 1, ApitEmployerEvidenceSource::Posting, [
            'legal_name' => $profile->legalName,
            'tin' => $profile->tin,
            'address' => $profile->address,
        ]);
    }

    public function confirm(PayrollPayslip $anchor, int $expectedVersion, int $actor, array $employer): PayrollPayRunEmployerRevision
    {
        $run = $anchor->payRun()->where('organization_unit_id', $anchor->organization_unit_id)->lockForUpdate()->firstOrFail();
        $payoutDate = $run->period()->sole()->payout_date->toDateString();
        $run->load('financeJournal.currency:id,code');
        if (! $run->hasPostedLkrPayrollJournal($payoutDate)) {
            throw new ConflictHttpException('Reconcile the posted LKR payroll journal before confirming the employer.');
        }

        $version = $run->employerRevisions()->orderByDesc('row_version')->lockForUpdate()->first()?->row_version ?? 0;
        if ($version !== $expectedVersion) {
            throw new ConflictHttpException('The paying employer evidence changed. Refresh the review before saving.');
        }

        return $this->append($run, $payoutDate, $actor, $version + 1, ApitEmployerEvidenceSource::Reviewed, $employer);
    }

    /** @return array{legal_name: string, tin: ?string, address: string}|null */
    public function profileFor(PayrollPayslip $anchor): ?array
    {
        $captured = $anchor->payRun->employerEvidence;
        if ($captured !== null) {
            return $captured->employer;
        }

        $current = $this->profiles->find($anchor->tenant_id, $anchor->organization_unit_id);

        return $current === null ? null : ['legal_name' => $current->legalName, 'tin' => $current->tin, 'address' => $current->address];
    }

    /** @return array{legal_name: string, tin: string, address: string}|null */
    public static function confirmedPayerFor(PayrollPayslip $slip): ?array
    {
        $run = $slip->payRun;
        $revision = $run->employerEvidence;
        $payer = $revision?->employer;

        return $run->organization_unit_id === $slip->organization_unit_id && $revision?->confirmedFor($run->period->payout_date->toDateString())
            && self::validTin($payer['tin'] ?? null) ? $payer : null;
    }

    public function display(PayrollPayRunEmployerRevision $revision): array
    {
        $profile = $revision->employer;

        return [
            'row_version' => $revision->row_version,
            'source' => $revision->source->value,
            'payout_date' => $revision->payout_date->toDateString(),
            'observed_on' => $revision->observed_on->toDateString(),
            'legal_name' => $profile['legal_name'],
            'tin_ending' => substr($profile['tin'], -4),
            'address' => $profile['address'],
            'evidence_reference' => $profile['evidence_reference'] ?? null,
            'recorded_at' => $revision->created_at->toISOString(),
            'recorder' => $revision->recorder?->only(['first_name', 'last_name']),
        ];
    }

    public static function validTin(?string $tin): bool
    {
        return preg_match('/\A[0-9]{9}\z/', $tin ?? '') === 1;
    }

    private function append(PayrollPayRun $run, string $payoutDate, int $actor, int $version, ApitEmployerEvidenceSource $source, array $employer): PayrollPayRunEmployerRevision
    {
        return $run->employerRevisions()->create([
            'tenant_id' => $run->tenant_id,
            'recorded_by' => $actor,
            'row_version' => $version,
            'payout_date' => $payoutDate,
            'observed_on' => $this->timezones->todayDateString($run->tenant_id, $run->organization_unit_id),
            'source' => $source,
            'employer' => $employer,
        ]);
    }
}
