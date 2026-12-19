<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\OrganizationUnitDirectoryInterface;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Payroll\Models\PayrollApitAnnualEmployerRevision;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollApitAnnualEmployer
{
    public function __construct(
        private readonly OrganizationUnitDirectoryInterface $units,
        private readonly TimezoneResolverInterface $timezones,
        private readonly PayrollApitCertificateEvidence $employment,
    ) {}

    /** @return Builder<PayrollApitAnnualEmployerRevision> */
    public function workspace(int $tenant, int $workspace): Builder
    {
        return PayrollApitAnnualEmployerRevision::query()->forTenant($tenant)->where('organization_unit_id', $workspace);
    }

    public function active(int $tenant, int $workspace, int $id, bool $lock = false): PayrollApitAnnualEmployerRevision
    {
        $revision = $this->workspace($tenant, $workspace)->when($lock, fn (Builder $query) => $query->lockForUpdate())->findOrFail($id);
        if ($revision->withdrawal_reason !== null || $revision->replacement()->exists()) {
            throw new ConflictHttpException('This employer review has changed. Reopen it from the annual employer list.');
        }

        return $revision;
    }

    public function confirm(int $tenant, int $workspace, int $year, int $actor, int $version, array $employer): PayrollApitAnnualEmployerRevision
    {
        $start = sprintf('%04d-04-01', $year);
        if ($start > $this->timezones->todayDateString($tenant, $workspace)) {
            throw ValidationException::withMessages(['year' => 'Choose an assessment year that has started in this workspace.']);
        }
        $this->units->assertActive($tenant, [$workspace], lockForUpdate: true);
        $revisions = $this->workspace($tenant, $workspace)->where('assessment_start', $start);
        $previous = $revisions->lockForUpdate()->lazyByIdDesc(50)
            ->first(fn (PayrollApitAnnualEmployerRevision $row): bool => $row->employer['tin'] === $employer['tin']);
        if (($previous?->row_version ?? 0) !== $version) {
            throw new ConflictHttpException('The annual employer evidence changed. Refresh the employer list before saving.');
        }

        return $this->append($tenant, $workspace, $actor, $start, $employer, $previous);
    }

    public function withdraw(int $tenant, int $workspace, int $id, int $actor, int $version, string $reason): PayrollApitAnnualEmployerRevision
    {
        $this->units->assertActive($tenant, [$workspace], lockForUpdate: true);
        $current = $this->active($tenant, $workspace, $id, lock: true);
        if ($current->row_version !== $version) {
            throw new ConflictHttpException('The annual employer evidence changed. Refresh the employer list before saving.');
        }
        $year = $current->employerYear();
        if ($this->employment->latestExternalRegisters($tenant, $year->start, $year->tin, [$workspace])->valid()) {
            throw new ConflictHttpException('Remove or reconcile the external payroll registers in this workspace before withdrawing the employer review.');
        }

        return $this->append($tenant, $workspace, $actor, $year->start, $current->employer, $current, $reason);
    }

    public function display(PayrollApitAnnualEmployerRevision $revision): array
    {
        return [
            'id' => $revision->id,
            'row_version' => $revision->row_version,
            'assessment_start' => $revision->assessment_start->toDateString(),
            'legal_name' => $revision->employer['legal_name'],
            'tin_ending' => substr($revision->employer['tin'], -4),
            'evidence_reference' => $revision->employer['evidence_reference'],
            'certificate_evidence' => $revision->employer['certificate_evidence'] ?? null,
            'withdrawal_reason' => $revision->withdrawal_reason,
            'reviewed_at' => $revision->created_at->toISOString(),
            'reviewer' => $revision->reviewer?->only(['first_name', 'last_name']),
        ];
    }

    public function forCertificate(int $tenant, int $workspace, int $id, bool $lock = false): PayrollApitAnnualEmployerRevision
    {
        $revision = $this->active($tenant, $workspace, $id, $lock);
        $certificate = $revision->employer['certificate_evidence'] ?? null;
        if (blank($certificate['address'] ?? null) || blank($certificate['authority_reference'] ?? null)) {
            throw ValidationException::withMessages(['employer' => 'Verify the employer address and authority to issue a T-10 in the annual employer review.']);
        }

        return $revision;
    }

    private function append(int $tenant, int $workspace, int $actor, string $start, array $employer, ?PayrollApitAnnualEmployerRevision $previous, ?string $reason = null): PayrollApitAnnualEmployerRevision
    {
        return $this->workspace($tenant, $workspace)->create([
            'tenant_id' => $tenant,
            'organization_unit_id' => $workspace,
            'reviewed_by' => $actor,
            'replaces_id' => $previous?->id,
            'assessment_start' => $start,
            'employer_key' => $previous?->employer_key ?? $this->employment->employerToken($tenant, $workspace, $employer['tin']),
            'row_version' => ($previous?->row_version ?? 0) + 1,
            'employer' => $employer,
            'withdrawal_reason' => $reason,
        ]);
    }
}
