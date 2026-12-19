<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\ApitEmployerYear;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Models\PayrollApitCertificateEvidenceRevision;
use Modules\Payroll\Models\PayrollPayslip;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollApitCertificateEvidence
{
    public function __construct(
        private readonly PayrollPayRunEmployerEvidence $employers,
        private readonly PayrollApitOpeningEvidence $openingEvidence,
    ) {}

    /** @return Builder<PayrollApitCertificateEvidenceRevision> */
    private function revisions(int $tenant, int $workspace, string $assessmentStart, int $employeeId): Builder
    {
        return PayrollApitCertificateEvidenceRevision::query()->forTenant($tenant)
            ->where('organization_unit_id', $workspace)
            ->where('employee_id', $employeeId)
            ->where('assessment_start', $assessmentStart);
    }

    public function hasRecordedEvidence(int $tenant, int $workspace, string $assessmentStart, int $employeeId): bool
    {
        return $this->revisions($tenant, $workspace, $assessmentStart, $employeeId)->whereNotNull('evidence')->exists();
    }

    public function history(int $tenant, int $workspace, string $assessmentStart, int $employeeId, int $page, int $perPage): LengthAwarePaginator
    {
        $revisions = $this->revisions($tenant, $workspace, $assessmentStart, $employeeId);
        $history = (clone $revisions)->with('reviewer:id,first_name,last_name')->orderByDesc('row_version')
            ->paginate($perPage, ['*'], 'page', $page);
        $precedingVersions = $history->getCollection()
            ->filter(fn (PayrollApitCertificateEvidenceRevision $row): bool => $row->evidence === null)
            ->map(fn (PayrollApitCertificateEvidenceRevision $row): int => $row->row_version - 1);
        $preceding = $revisions->whereIn('row_version', $precedingVersions)->get(['row_version', 'evidence'])->keyBy('row_version');

        return $history->through(fn (PayrollApitCertificateEvidenceRevision $row): array => $this->display($row, $preceding->get($row->row_version - 1)?->evidence['employer_tin'] ?? null));
    }

    /**
     * @param  list<int>  $employeeIds
     * @param  list<int>  $workspaces
     * @return array<int, array<int, PayrollApitCertificateEvidenceRevision>>
     */
    public function latestForEmployees(int $tenant, string $assessmentStart, string $tin, array $employeeIds, array $workspaces): array
    {
        $latest = [];
        $revisions = PayrollApitCertificateEvidenceRevision::query()->forTenant($tenant)
            ->where('assessment_start', $assessmentStart)->whereIn('employee_id', $employeeIds)
            ->whereIn('organization_unit_id', $workspaces);

        foreach ($this->forEmployer($revisions, $tin) as $revision) {
            $latest[$revision->employee_id][$revision->organization_unit_id] ??= $revision;
        }

        return $latest;
    }

    public function latestExternalRegisters(int $tenant, string $assessmentStart, string $tin, array $workspaces, bool $outsideAccess = false, ?int $employeeId = null): Generator
    {
        $revisions = PayrollApitCertificateEvidenceRevision::query()->forTenant($tenant)->where('assessment_start', $assessmentStart)
            ->when($employeeId !== null, fn (Builder $query) => $query->where('employee_id', $employeeId));
        if ($outsideAccess) {
            $revisions->whereNotIn('organization_unit_id', $workspaces);
        } else {
            $revisions->whereIn('organization_unit_id', $workspaces)->with('employee:id,display_name,employee_number', 'employee.currentTaxIdentityReview');
        }
        $seen = [];
        foreach ($this->forEmployer($revisions, $tin) as $revision) {
            $key = "$revision->employee_id:$revision->organization_unit_id";
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if (isset($revision->activeEvidence()['external_register'])) {
                yield $revision;
            }
        }
    }

    /** @param Builder<PayrollApitCertificateEvidenceRevision> $revisions */
    private function forEmployer(Builder $revisions, string $tin): Generator
    {
        $unassignedWithdrawals = [];
        // IDs advance under the employee lock. A legacy withdrawal closed the immediately preceding record for that workspace.
        foreach ($revisions->lazyByIdDesc(100) as $revision) {
            $details = $revision->evidence;
            $key = "$revision->employee_id:$revision->organization_unit_id";
            if ($details === null) {
                $unassignedWithdrawals[$key] = $revision;

                continue;
            }
            $withdrawal = $unassignedWithdrawals[$key] ?? null;
            unset($unassignedWithdrawals[$key]);
            if (($details['employer_tin'] ?? null) !== $tin) {
                continue;
            }
            if ($withdrawal !== null) {
                yield $withdrawal;
            }
            yield $revision;
        }
    }

    public static function classificationOn(array $periods, string $payoutDate): ?string
    {
        foreach ($periods as $period) {
            if ($payoutDate < $period['from']) {
                break;
            }
            if ($payoutDate <= $period['through']) {
                return $period['classification'];
            }
        }

        return null;
    }

    public function employerToken(int $tenant, int $workspace, ?string $tin): ?string
    {
        if (! PayrollPayRunEmployerEvidence::validTin($tin)) {
            return null;
        }

        return hash_hmac('sha256', "$tenant:$workspace:$tin", (string) config('app.key'));
    }

    public function record(PayrollPayslip $anchor, string $assessmentStart, int $actor, int $expectedVersion, ?array $evidence, ?string $withdrawalReason, ?int $externalEmployeeId = null): PayrollApitCertificateEvidenceRevision
    {
        $run = $anchor->payRun()->where('organization_unit_id', $anchor->organization_unit_id)->lockForUpdate()->firstOrFail();
        if ($run->status !== PayRunStatus::Paid) {
            throw new ConflictHttpException('This payroll payment changed. Open a paid payslip to review employment evidence.');
        }
        $run->setRelation('employerEvidence', $run->employerRevisions()->orderByDesc('row_version')->lockForUpdate()->first());
        $anchor->setRelation('payRun', $run);
        $profile = $this->employers->profileFor($anchor);
        $tin = $profile['tin'] ?? null;
        if (! PayrollPayRunEmployerEvidence::validTin($tin)) {
            throw ValidationException::withMessages(['employer' => 'Confirm the paying employer with a nine-digit TIN before reviewing employment evidence.']);
        }
        $scope = new ApitEmployerYear($anchor->tenant_id, $anchor->organization_unit_id, $assessmentStart, $tin, $profile['legal_name']);
        $confirmed = $run->employerEvidence?->confirmedFor($run->period()->sole(['payout_date'])->payout_date->toDateString()) ?? false;
        if ($externalEmployeeId !== null) {
            abort_unless($confirmed, 422, 'Verify the paying employer before reviewing an external register.');

            return $this->recordExternal($scope, $externalEmployeeId, $actor, $expectedVersion, $evidence);
        }

        // The employee row also serializes the first review from different payroll payments or registers.
        $employee = $anchor->employee()->lockForUpdate()->firstOrFail(['id']);

        return $this->append($scope, $employee, $actor, $expectedVersion, $evidence, $withdrawalReason, $confirmed, $anchor);
    }

    public function externalEmployee(ApitEmployerYear $scope, int $employeeId, bool $lock = false): HrEmployee
    {
        $employee = HrEmployee::query()->forTenant($scope->tenant, $scope->workspace)
            ->where('organization_unit_id', $scope->workspace)->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($employeeId);
        if ($employee !== null) {
            return $employee;
        }

        $previous = $this->revisions($scope->tenant, $scope->workspace, $scope->start, $employeeId);
        foreach ($this->forEmployer($previous, $scope->tin) as $record) {
            if (isset($record->activeEvidence()['external_register'])) {
                return $record->employee()->when($lock, fn (Builder $query) => $query->lockForUpdate())->firstOrFail();
            }
        }

        abort(404);
    }

    public function recordExternal(ApitEmployerYear $scope, int $employeeId, int $actor, int $expectedVersion, array $evidence): PayrollApitCertificateEvidenceRevision
    {
        $employee = $this->externalEmployee($scope, $employeeId, lock: true);

        return $this->append($scope, $employee, $actor, $expectedVersion, $evidence, null, confirmed: true);
    }

    private function append(ApitEmployerYear $scope, HrEmployee $employee, int $actor, int $expectedVersion, ?array $evidence, ?string $withdrawalReason, bool $confirmed, ?PayrollPayslip $anchor = null): PayrollApitCertificateEvidenceRevision
    {
        $revisions = $this->revisions($scope->tenant, $scope->workspace, $scope->start, $employee->id)->lockForUpdate();
        $current = $this->forEmployer(clone $revisions, $scope->tin)->current();
        if (($current?->row_version ?? 0) !== $expectedVersion) {
            throw new ConflictHttpException('Certificate evidence changed. Refresh the review before saving.');
        }
        $prior = $current?->activeEvidence();
        if ($anchor === null && ($evidence['external_register'] ?? null) === null && ! isset($prior['external_register'])) {
            throw ValidationException::withMessages(['external_register' => 'Enter a payroll register for this employee.']);
        }
        if ($evidence === null && $prior === null) {
            throw new ConflictHttpException('There is no certificate evidence to withdraw.');
        }
        if ($evidence !== null) {
            $token = $this->employerToken($scope->tenant, $scope->workspace, $scope->tin);
            if (! hash_equals($token, $evidence['employer_token'])) {
                throw new ConflictHttpException('The paying employer changed. Refresh the review and verify the evidence before saving.');
            }
            unset($evidence['employer_token']);
            $evidence['employer_tin'] = $scope->tin;
            $evidence['periods'] = $this->validatePeriods($evidence['periods'], $scope->start);
            $priorFiling = $prior['filing'] ?? null;
            if (isset($evidence['filing'])) {
                if (mb_strlen($evidence['pay_sheet_serial']) > 10 || ! PayrollApitWorksheetCsv::safeText($evidence['pay_sheet_serial'])) {
                    throw ValidationException::withMessages(['pay_sheet_serial' => 'Use a plain-text pay-sheet serial of up to 10 characters for annual filing.']);
                }
                if (! $confirmed) {
                    throw ValidationException::withMessages(['filing' => 'Confirm the paying employer for this payment before recording annual filing particulars.']);
                }
                $identity = $employee->currentTaxIdentityReview()->first();
                if ($identity?->identity === null) {
                    throw new ConflictHttpException('The employee tax identity is no longer reviewed. Verify it in HR and reload this review.');
                }
                if ($identity->row_version !== (int) $evidence['filing']['expected_identity_version']) {
                    throw new ConflictHttpException('The employee tax identity changed. Reload this review and verify the annual filing particulars.');
                }
                unset($evidence['filing']['expected_identity_version']);
                $evidence['filing'] = $this->validateFiling($evidence['filing'], $priorFiling, $scope->start, $identity->id);
            } elseif (! array_key_exists('filing', $evidence) && $priorFiling !== null) {
                $evidence['filing'] = $priorFiling;
            }
            if (isset($evidence['opening_review'])) {
                abort_if($anchor === null, 422, 'Review an opening balance from the payslip that used it.');
                $evidence['opening_review'] = $this->openingEvidence->verify($anchor, $employee, $scope->tin, $evidence['periods'], $evidence['opening_review']);
            } elseif (! array_key_exists('opening_review', $evidence) && isset($prior['opening_review'])) {
                $evidence['opening_review'] = $prior['opening_review'];
            }
            if (isset($evidence['external_register'])) {
                if (! $confirmed) {
                    throw ValidationException::withMessages(['external_register' => 'Verify the paying employer before recording a payroll register.']);
                }
                $evidence['external_register'] = $this->openingEvidence->verifyExternalRegister(
                    $scope, $employee, $evidence['periods'], $evidence['external_register'],
                );
                if ($scope->reviewRevisionId !== null) {
                    $evidence['external_register']['employer_review_revision_id'] = $scope->reviewRevisionId;
                }
            } elseif (! array_key_exists('external_register', $evidence) && isset($prior['external_register'])) {
                $evidence['external_register'] = $prior['external_register'];
            }
            if (($evidence['external_register'] ?? null) !== null || ! isset($prior['external_register'])) {
                unset($evidence['external_register_removal_reason']);
            }
        }
        $lastVersion = $revisions->orderByDesc('row_version')->first(['row_version'])?->row_version ?? 0;

        return PayrollApitCertificateEvidenceRevision::query()->create([
            'tenant_id' => $scope->tenant,
            'organization_unit_id' => $scope->workspace,
            'employee_id' => $employee->id,
            'assessment_start' => $scope->start,
            'reviewed_by' => $actor,
            'row_version' => $lastVersion + 1,
            'evidence' => $evidence ?? ['employer_tin' => $scope->tin],
            'withdrawal_reason' => $withdrawalReason,
        ]);
    }

    public function display(PayrollApitCertificateEvidenceRevision $revision, ?string $historicalTin = null): array
    {
        $details = $revision->evidence;
        $tin = $historicalTin ?? $details['employer_tin'] ?? null;
        $filing = $details['filing'] ?? null;
        if ($filing !== null) {
            $filing['has_address'] = filled($filing['address'] ?? null);
            unset($filing['address'], $filing['identity_revision_id']);
        }
        $openingReview = $details['opening_review'] ?? null;
        $externalRegister = $details['external_register'] ?? null;

        return [
            'row_version' => $revision->row_version,
            'reviewed_at' => $revision->created_at->toISOString(),
            'reviewer' => $revision->reviewer?->only(['first_name', 'last_name']),
            'employer_tin_ending' => $tin === null ? null : substr($tin, -4),
            'pay_sheet_serial' => $details['pay_sheet_serial'] ?? null,
            'periods' => $details['periods'] ?? [],
            'filing' => $filing,
            'external_register' => $externalRegister === null ? null : [
                'evidence_reference' => $externalRegister['evidence_reference'],
                'payment_count' => count($externalRegister['payments']),
            ],
            'external_register_removal_reason' => $details['external_register_removal_reason'] ?? null,
            'opening_review' => $openingReview === null ? null : [
                'prior_employer_tin_ending' => isset($openingReview['prior_employer_tin']) ? substr($openingReview['prior_employer_tin'], -4) : null,
                'external_payment_count' => count($openingReview['payments'] ?? []),
                'evidence_reference' => $openingReview['evidence_reference'],
            ],
            'withdrawal_reason' => $revision->withdrawal_reason,
        ];
    }

    public static function editableExternalRegister(?array $employment): ?array
    {
        $register = $employment['external_register'] ?? null;

        return $register === null ? null : [
            'evidence_reference' => $register['evidence_reference'],
            'payments' => array_map(static fn (array $payment): array => Arr::except($payment, ['classification', 'gross_taxable_remuneration']), $register['payments']),
        ];
    }

    private function validateFiling(array $filing, ?array $prior, string $start, int $identityRevision): array
    {
        if ($filing['employment_from'] < $start || $filing['employment_through'] > PayrollAssessmentYearWithholdingService::endsOn($start)
            || $filing['employment_through'] < $filing['employment_from']) {
            throw ValidationException::withMessages(['filing.employment_from' => 'Enter the employer service dates within this assessment year.']);
        }
        foreach (['name_with_initials', 'designation', 'address'] as $field) {
            if (! PayrollApitWorksheetCsv::safeText($filing[$field] ?? null)) {
                throw ValidationException::withMessages(['filing.'.$field => 'Use plain text without line breaks or formula prefixes.']);
            }
        }

        // Retain an address on an ordinary edit. When identity changes the reviewer must enter it again.
        if (! array_key_exists('address', $filing) && ($prior['identity_revision_id'] ?? null) === $identityRevision) {
            $filing['address'] = $prior['address'] ?? null;
        }
        if (isset($filing['threshold_review']) && ($filing['threshold_review']['payout_through'] < $start
            || $filing['threshold_review']['payout_through'] > PayrollAssessmentYearWithholdingService::endsOn($start))) {
            throw ValidationException::withMessages(['filing.threshold_review.payout_through' => 'Use a payout date within this assessment year.']);
        }
        if (! array_key_exists('threshold_review', $filing) && ($prior['identity_revision_id'] ?? null) === $identityRevision) {
            $filing['threshold_review'] = $prior['threshold_review'] ?? null;
        }
        $filing['identity_revision_id'] = $identityRevision;
        $filing['below_threshold_confirmed'] = (bool) ($filing['below_threshold_confirmed'] ?? false);

        return $filing;
    }

    private function validatePeriods(array $periods, string $start): array
    {
        $end = PayrollAssessmentYearWithholdingService::endsOn($start);
        $sorted = collect($periods)->sortBy('from');
        $lastThrough = null;
        foreach ($sorted as $index => $period) {
            if ($period['from'] < $start || $period['through'] > $end || $period['through'] < $period['from']) {
                throw ValidationException::withMessages(["periods.$index.from" => 'Enter a valid date range within this assessment year.']);
            }
            if ($lastThrough !== null && $period['from'] <= $lastThrough) {
                throw ValidationException::withMessages(["periods.$index.from" => 'Employment evidence dates cannot overlap.']);
            }
            $lastThrough = $period['through'];
        }

        return $sorted->values()->all();
    }
}
