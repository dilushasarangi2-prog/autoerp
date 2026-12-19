<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Hr\Models\HrEmployeeTaxIdentityRevision;
use Modules\Payroll\Enums\TerminalBenefitScheduleEvidenceStatus;
use Modules\Payroll\Enums\TerminalBenefitStatus;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Models\PayrollTerminalBenefitEmployerRevision;
use Modules\Payroll\Models\PayrollTerminalBenefitScheduleReview;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollTerminalBenefitScheduleEvidence
{
    public function state(PayrollTerminalBenefit $benefit): ?TerminalBenefitScheduleEvidenceStatus
    {
        if (! $this->isPosted($benefit)) {
            return null;
        }
        $review = $benefit->scheduleEvidence;
        if ($review === null) {
            return TerminalBenefitScheduleEvidenceStatus::Missing;
        }

        return $review->employer_revision_id === $benefit->employerEvidence?->id
            && $review->identity_revision_id === $benefit->employeeForFiling?->currentTaxIdentityReview?->id
            ? TerminalBenefitScheduleEvidenceStatus::Current
            : TerminalBenefitScheduleEvidenceStatus::Stale;
    }

    public function sources(PayrollTerminalBenefit $benefit): array
    {
        $payer = $benefit->employerEvidence;
        $identity = $benefit->employeeForFiling?->currentTaxIdentityReview;
        $canReview = $payer !== null && $identity?->identity !== null && $this->isPosted($benefit);

        return [
            'employer' => $payer === null ? null : ['legal_name' => $payer->employer['legal_name'], 'tin_ending' => substr($payer->employer_tin, -4)],
            'employee_identity' => $this->maskedIdentity($identity),
            'token' => $canReview ? $this->token($benefit, $payer, $identity) : null,
            'status' => $this->state($benefit)?->value,
        ];
    }

    /** @return Builder<PayrollTerminalBenefitScheduleReview> */
    public function history(PayrollTerminalBenefit $benefit): Builder
    {
        return $benefit->scheduleReviews()->getQuery()->with(['identityRevision', 'reviewer:id,first_name,last_name'])->orderByDesc('row_version');
    }

    public function record(PayrollTerminalBenefit $benefit, int $actor, array $input): PayrollTerminalBenefitScheduleReview
    {
        return DB::transaction(function () use ($benefit, $actor, $input): PayrollTerminalBenefitScheduleReview {
            $employee = $benefit->employeeForFiling()->lockForUpdate()->firstOrFail(['id']);
            $locked = PayrollTerminalBenefit::query()->inWorkspace($benefit->tenant_id, $benefit->organization_unit_id)
                ->lockForUpdate()->findOrFail($benefit->id);
            if (! $this->isPosted($locked)) {
                throw new ConflictHttpException('Review Schedule 02 employee evidence on a posted award.');
            }

            $version = $locked->scheduleReviews()->orderByDesc('row_version')->lockForUpdate()->first(['row_version'])?->row_version ?? 0;
            if ($version !== (int) $input['expected_version']) {
                throw new ConflictHttpException('The Schedule 02 review changed. Refresh the evidence before saving.');
            }

            $payer = $locked->employerEvidence()->first();
            $identity = $employee->currentTaxIdentityReview()->first();
            if ($payer === null || $identity?->identity === null || ! hash_equals($this->token($locked, $payer, $identity), $input['source_token'])) {
                throw new ConflictHttpException('The paying employer or employee tax identity changed. Refresh and verify the current source reviews.');
            }
            if ($input['service_from'] > $locked->termination_date->toDateString()) {
                throw ValidationException::withMessages(['service_from' => 'Enter the documented start of employment on or before the recorded last day.']);
            }

            return $locked->scheduleReviews()->create([
                'tenant_id' => $locked->tenant_id,
                'employer_revision_id' => $payer->id,
                'identity_revision_id' => $identity->id,
                'reviewed_by' => $actor,
                'row_version' => $version + 1,
                'service_from' => $input['service_from'],
                'evidence' => Arr::only($input, ['name_with_initials', 'pay_sheet_serial', 'evidence_reference']),
            ])->load(['identityRevision', 'reviewer:id,first_name,last_name']);
        }, attempts: 3);
    }

    public function display(PayrollTerminalBenefitScheduleReview $review): array
    {
        return $review->evidence + [
            'row_version' => $review->row_version,
            'service_from' => $review->service_from->toDateString(),
            'employee_identity' => $this->maskedIdentity($review->identityRevision),
            'reviewed_at' => $review->created_at->toISOString(),
            'reviewer' => $review->reviewer?->only(['first_name', 'last_name']),
        ];
    }

    private function isPosted(PayrollTerminalBenefit $benefit): bool
    {
        return in_array($benefit->status, [TerminalBenefitStatus::Posted, TerminalBenefitStatus::Resolved], true);
    }

    private function token(PayrollTerminalBenefit $benefit, PayrollTerminalBenefitEmployerRevision $payer, HrEmployeeTaxIdentityRevision $identity): string
    {
        return hash_hmac('sha256', "schedule-02:$benefit->tenant_id:$benefit->id:$payer->id:$identity->id", (string) config('app.key'));
    }

    private function maskedIdentity(?HrEmployeeTaxIdentityRevision $revision): ?array
    {
        $identity = $revision?->identity;
        if ($identity === null) {
            return null;
        }

        return [
            'legal_name' => $identity['legal_name'],
            'identity_type' => $identity['identity_type'],
            'identity_ending' => strlen($identity['identity_number']) > 4 ? substr($identity['identity_number'], -4) : null,
            'tin_ending' => isset($identity['tin']) ? substr($identity['tin'], -4) : null,
            'tin_exception_year' => $identity['tin_not_required_year'] ?? null,
        ];
    }
}
