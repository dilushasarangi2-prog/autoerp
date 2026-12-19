<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Contracts\OrganizationUnitUserAccessCheckerInterface;
use Modules\Core\Contracts\TenantPrivateFileServiceInterface;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmployeeTaxIdentityRevision;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Hr\Services\EmployeeTaxIdentityService;
use Modules\OrganizationUnit\Contracts\OrganizationUnitLegalProfileReaderInterface;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollApitCertificate;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Tenant\Models\TenantModel;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final class PayrollApitCertificateIssuance
{
    public const MAX_PDF_KB = 5120;

    public function __construct(
        private readonly PayrollApitCertificateReview $review,
        private readonly OrganizationUnitUserAccessCheckerInterface $access,
        private readonly TenantPrivateFileServiceInterface $files,
        private readonly TimezoneResolverInterface $timezones,
        private readonly EmployeeQueryService $employees,
        private readonly EmployeeTaxIdentityService $employeeIdentity,
        private readonly OrganizationUnitLegalProfileReaderInterface $profiles,
        private readonly DecimalMath $math,
        private readonly PayrollApitCertificateEvidence $employmentEvidence,
        private readonly PayrollApitOpeningEvidence $openingEvidence,
        private readonly PayrollApitAnnualEmployer $annualEmployers,
    ) {}

    public function anchor(int $tenant, int $workspace, int $id): PayrollPayslip
    {
        return PayrollPayslip::query()->forTenant($tenant)->where('organization_unit_id', $workspace)
            ->where('status', PayslipStatus::Paid)
            ->with(['employee', 'payRun.period:id,payout_date', 'payRun.employerEvidence.recorder:id,first_name,last_name'])
            ->findOrFail($id);
    }

    public function prepare(PayrollPayslip $anchor, int $actor, array $details): array
    {
        $workspaces = $this->access->accessibleOrganizationUnitIds($actor, $anchor->tenant_id);
        $today = $this->timezones->todayDateString($anchor->tenant_id, $anchor->organization_unit_id);
        if ($details['signed_on'] > $today || $details['service_through'] > $details['signed_on']) {
            throw ValidationException::withMessages(['signed_on' => 'Use a signing date on or after the period of service and no later than today.']);
        }
        $review = $this->review->review($anchor, $today, $workspaces, 1, 1, forIssuance: true, remittedThrough: $details['signed_on']);
        $support = $review['issuance'];
        if ($support['employer'] === null || $support['coverage_incomplete'] || $review['totals'] === null || $support['sources'] === []) {
            throw ValidationException::withMessages(['coverage' => 'Verify the payer and reconcile all relevant payroll. The issuer needs access to every workspace that paid this employee for this employer.']);
        }
        if ($support['employee'] === null || $review['employment_classification'] === null || $support['serial'] === null) {
            throw ValidationException::withMessages(['employment' => 'Complete the employee tax identity, consistent employment classification, and one pay-sheet serial for the covered payments.']);
        }
        if ($support['openings'] !== [] || $support['external_registers'] !== []) {
            throw ValidationException::withMessages(['coverage' => 'Review the earlier balance against the other employer’s T-10, or use external payroll preparation for payments made by this employer.']);
        }
        $this->requireExternalRegisterAccess($anchor->tenant_id, $anchor->employee_id, $review['assessment_start'], $support['employer']['tin'], $workspaces);
        if (max(array_column($support['sources'], 'payout_date')) > $details['signed_on']) {
            throw ValidationException::withMessages(['signed_on' => 'The signing date cannot precede a payroll payment included in the certificate.']);
        }
        $this->checkServiceCoverage($review, $details);
        $dueOn = $this->certificateDueDate($details, $review['assessment_start'], $review['assessment_end']);
        $fields = [
            'assessment_start' => $review['assessment_start'],
            'assessment_end' => $review['assessment_end'],
            'employee' => $this->certificateIdentity($support['employee'], $review['assessment_start'], $review['totals'], $details),
            'employer' => Arr::only($support['employer'], ['legal_name', 'tin', 'address']),
            'employment_classification' => $review['employment_classification'],
            'pay_sheet_serial' => $support['serial'],
            'amounts' => $review['totals'],
            'due_on' => $dueOn,
            ...$details,
        ];

        return $this->prepared($anchor->tenant_id, $anchor->organization_unit_id, $anchor->employee_id, $workspaces,
            $fields, $support['identity_revision_id'], $support['sources']);
    }

    public function issue(PayrollPayslip $anchor, int $actor, array $details, string $fingerprint, bool $replace, UploadedFile $pdf): PayrollApitCertificate
    {
        return $this->storeSigned($anchor->tenant_id, $anchor->organization_unit_id, $anchor->employee_id, $actor, $fingerprint, $replace, $pdf,
            function () use ($anchor, $actor, $details): array {
                // Keep the same run-before-employee lock order as employment evidence reviews.
                $anchor->payRun()->lockForUpdate()->firstOrFail(['id']);
                $anchor->employee()->lockForUpdate()->firstOrFail(['id']);

                return $this->prepare($this->anchor($anchor->tenant_id, $anchor->organization_unit_id, $anchor->id), $actor, $details);
            });
    }

    public function prepareExternal(int $tenant, int $workspace, int $employeeId, int $actor, array $details, array $external): array
    {
        $employee = $this->employees->employee($employeeId, $tenant, $workspace);
        abort_unless($employee->organization_unit_id === $workspace, 404);
        $identity = $this->currentIdentity($employee);
        $profile = $this->profiles->find($tenant, $workspace);
        if ($profile === null || ! PayrollPayRunEmployerEvidence::validTin($profile->tin) || $profile->tin !== $external['employer_tin']
            || trim($profile->legalName) === '' || trim($profile->address) === '') {
            throw ValidationException::withMessages(['external.employer_tin' => 'Check the documented payer against the issuing workspace’s legal profile. Its name, TIN and address must be complete.']);
        }
        $payer = ['legal_name' => $profile->legalName, 'tin' => $profile->tin, 'address' => $profile->address];

        return $this->prepareExternalPayroll($tenant, $workspace, $employeeId, $actor, $details, $external, $payer, $identity);
    }

    private function prepareExternalPayroll(int $tenant, int $workspace, int $employeeId, int $actor, array $details, array $external, array $payer, HrEmployeeTaxIdentityRevision $identity): array
    {
        $tin = $payer['tin'];
        $historical = isset($external['employer_review_id']);

        $today = $this->timezones->todayDateString($tenant, $workspace);
        $start = PayrollAssessmentYearWithholdingService::startsOn($external['payout_from']);
        $end = PayrollAssessmentYearWithholdingService::endsOn($start);
        $dueOn = $this->certificateDueDate($details, $start, $end, allowServiceOutsideYear: true);
        if ($details['signed_on'] > $today || $details['service_through'] > $details['signed_on'] || $external['payout_through'] > $details['signed_on']) {
            throw ValidationException::withMessages(['signed_on' => 'Use a signing date on or after the covered service and payments, and no later than today.']);
        }
        if ($external['payout_through'] > $end) {
            throw ValidationException::withMessages(['external.payout_through' => 'Keep the external payouts within a single April-to-March assessment year.']);
        }
        if ($external['remittance_reference'] === null && $this->math->isPositive($external['amounts']['remitted'])) {
            $field = $historical ? 'remittance_reference' : 'external.remittance_reference';
            throw ValidationException::withMessages([$field => 'Enter the source for remittances made by the signing date.']);
        }

        $amounts = $this->externalAmounts($external['amounts'], $historical ? 'remitted' : 'external.amounts.remitted');
        $workspaces = $this->access->accessibleOrganizationUnitIds($actor, $tenant);
        if (! $historical) {
            $this->requireExternalRegisterAccess($tenant, $employeeId, $start, $tin, $workspaces);
            $registerIds = $this->checkExternalRegisters($tenant, $employeeId, $start, $tin, $workspaces, $identity->id, $external, $amounts);
            if ($registerIds !== []) {
                $external['register_revision_ids'] = $registerIds;
            }
        }
        $sources = [];
        $paid = PayrollPayslip::query()->forTenant($tenant)->where('employee_id', $employeeId)->where('status', PayslipStatus::Paid)
            ->whereHas('payRun.period', static fn (Builder $periods) => $periods->whereBetween('payout_date', [$start, $end]))
            ->select('id', 'pay_run_id', 'organization_unit_id')
            ->with(['payRun:id,pay_period_id', 'payRun.period:id,payout_date', 'payRun.employerEvidence']);
        $anchor = null;
        foreach ($paid->lazyById(100) as $slip) {
            $payout = $slip->payRun->period->payout_date->toDateString();
            $paymentPayer = $slip->payRun->employerEvidence;
            if (! ($paymentPayer?->confirmedFor($payout) ?? false)) {
                throw ValidationException::withMessages(['coverage' => 'Verify the payer for all AutoERP payments before combining them with external payroll.']);
            }
            if ($paymentPayer->employer['tin'] !== $tin) {
                continue;
            }
            if (! in_array($slip->organization_unit_id, $workspaces, true)) {
                throw ValidationException::withMessages(['coverage' => 'The issuer needs access to every workspace that paid this employee for this employer.']);
            }
            $overlaps = isset($external['payout_dates']) ? in_array($payout, $external['payout_dates'], true)
                : ($payout >= $external['payout_from'] && $payout <= $external['payout_through']);
            if ($overlaps) {
                throw ValidationException::withMessages(['external.payout_through' => 'The external payout window overlaps AutoERP payroll for this employer. Reconcile the source records before preparing a certificate.']);
            }
            if ($payout > $details['signed_on']) {
                throw ValidationException::withMessages(['signed_on' => 'The signing date cannot precede a payroll payment included in the certificate.']);
            }
            $anchor ??= $slip;
        }
        if ($anchor !== null) {
            $review = $this->review->review($this->anchor($tenant, $anchor->organization_unit_id, $anchor->id), $today, $workspaces, 1, 1,
                forIssuance: true, remittedThrough: $details['signed_on']);
            $source = $review['issuance'];
            if ($source['coverage_incomplete'] || $review['totals'] === null || $source['sources'] === []
                || $review['employment_classification'] !== $external['employment_classification'] || $source['serial'] !== $external['pay_sheet_serial']) {
                throw ValidationException::withMessages(['coverage' => 'Reconcile the posted payroll and confirm the same employment classification and pay-sheet serial for both sources.']);
            }
            $this->checkServiceCoverage($review, $details);
            foreach ($source['openings'] as $opening) {
                if ($external['payout_from'] > $opening['through'] || $this->math->compare($amounts['gross_taxable_remuneration'], $opening['taxable_pay']) < 0
                    || $this->math->compare($amounts['employee_withholding'], $opening['withheld']) < 0) {
                    throw ValidationException::withMessages(['coverage' => 'The reviewed external payroll does not cover the earlier taxable pay and deductions used by AutoERP.']);
                }
            }
            $external['opening_evidence_ids'] = array_column($source['openings'], 'id');
            foreach ($review['totals'] as $field => $value) {
                $amounts[$field] = $this->math->add($amounts[$field], $value);
            }
            $sources = $source['sources'];
        }

        $fields = [
            'assessment_start' => $start, 'assessment_end' => $end,
            'employee' => $this->certificateIdentity($identity->identity, $start, $amounts, $details),
            'employer' => $payer,
            'employment_classification' => $external['employment_classification'],
            'pay_sheet_serial' => $external['pay_sheet_serial'], 'amounts' => $amounts, 'due_on' => $dueOn, ...$details,
            'external_reference' => $external['reference'],
        ];

        return $this->prepared($tenant, $workspace, $employeeId, $workspaces, $fields, $identity->id, $sources, $external);
    }

    public function historicalDraft(int $tenant, int $workspace, int $employerId, int $employeeId, int $actor): array
    {
        [$payer, , $external] = $this->historicalSource($tenant, $workspace, $employerId, $employeeId, $actor);

        return [
            'employer' => ['legal_name' => $payer['legal_name'], 'tin_ending' => substr($payer['tin'], -4), 'address' => $payer['address']],
            'employment_classification' => $external['employment_classification'],
            'pay_sheet_serial' => $external['pay_sheet_serial'],
            'payout_from' => $external['payout_from'],
            'payout_through' => $external['payout_through'],
            'service_from' => $external['service_from'],
            'service_through' => $external['service_through'],
            'amounts' => $external['amounts'],
        ];
    }

    public function prepareHistorical(int $tenant, int $workspace, int $employerId, int $employeeId, int $actor, array $details, array $reconciliation, bool $lock = false): array
    {
        [$payer, $identity, $external] = $this->historicalSource($tenant, $workspace, $employerId, $employeeId, $actor, $lock);
        $external['register_checked'] = true;
        $external['amounts'] += Arr::only($reconciliation, ['arrears_credit', 'remitted']);
        $external['remittance_reference'] = $reconciliation['remittance_reference'] ?? null;
        $external['arrears_credit_reference'] = $reconciliation['arrears_credit_reference'] ?? null;
        if ($external['arrears_credit_reference'] === null && $this->math->isPositive($external['amounts']['arrears_credit'])) {
            throw ValidationException::withMessages(['arrears_credit_reference' => 'Enter the source for the external salary arrears credit.']);
        }
        if (($external['service_from'] !== null && $details['service_from'] > $external['service_from'])
            || ($external['service_through'] !== null && $details['service_through'] < $external['service_through'])) {
            throw ValidationException::withMessages(['service_through' => 'Include the verified service dates recorded in the annual payroll evidence.']);
        }

        return $this->prepareExternalPayroll($tenant, $workspace, $employeeId, $actor, $details, $external, $payer, $identity);
    }

    public function issueHistorical(int $tenant, int $workspace, int $employerId, int $employeeId, int $actor, array $details, array $reconciliation, string $fingerprint, bool $replace, UploadedFile $pdf): PayrollApitCertificate
    {
        return $this->storeSigned($tenant, $workspace, $employeeId, $actor, $fingerprint, $replace, $pdf,
            function () use ($tenant, $workspace, $employerId, $employeeId, $actor, $details, $reconciliation): array {
                TenantModel::query()->lockForUpdate()->findOrFail($tenant, ['id']);

                return $this->prepareHistorical($tenant, $workspace, $employerId, $employeeId, $actor, $details, $reconciliation, lock: true);
            });
    }

    private function historicalSource(int $tenant, int $workspace, int $employerId, int $employeeId, int $actor, bool $lock = false): array
    {
        $employer = $this->annualEmployers->forCertificate($tenant, $workspace, $employerId, $lock);
        $scope = $employer->employerYear();
        $employee = $this->employmentEvidence->externalEmployee($scope, $employeeId, $lock);
        $identity = $this->currentIdentity($employee);
        $workspaces = $this->access->accessibleOrganizationUnitIds($actor, $tenant);
        $this->requireExternalRegisterAccess($tenant, $employeeId, $scope->start, $scope->tin, $workspaces);

        $payments = $references = $serials = $classes = $ids = $serviceFrom = $serviceThrough = [];
        $local = false;
        foreach ($this->employmentEvidence->latestExternalRegisters($tenant, $scope->start, $scope->tin, $workspaces, employeeId: $employeeId) as $revision) {
            $details = $revision->activeEvidence();
            $register = $this->openingEvidence->reviewedExternalRegister($details, $identity->id);
            if ($register === null) {
                throw ValidationException::withMessages(['coverage' => 'Refresh the reviewed external payroll register before preparing the certificate.']);
            }
            $local = $local || $revision->organization_unit_id === $workspace;
            $serials[$details['pay_sheet_serial']] = true;
            $references[$register['evidence_reference']] = true;
            $ids[] = $revision->id;
            $filing = $details['filing'] ?? null;
            if (($filing['identity_revision_id'] ?? null) === $identity->id) {
                $serviceFrom[] = $filing['employment_from'];
                $serviceThrough[] = $filing['employment_through'];
            }
            foreach ($register['payments'] as $payment) {
                $date = $payment['payout_date'];
                $entry = $payment + ['reference' => $register['evidence_reference']];
                if (isset($payments[$date]) && $payments[$date] !== $entry) {
                    throw ValidationException::withMessages(['coverage' => 'Resolve overlapping payouts in the reviewed external payroll registers.']);
                }
                $classes[$payment['classification']] = true;
                $payments[$date] = $entry;
            }
        }
        if (! $local || $payments === [] || count($classes) !== 1 || count($serials) !== 1) {
            throw ValidationException::withMessages(['coverage' => 'Verify an external register in this workspace and reconcile employment classification and pay-sheet serial across paying workspaces.']);
        }
        $amounts = [];
        foreach (['taxable_cash', 'taxable_non_cash', 'tax_on_tax', 'excluded_benefits', 'employee_withholding'] as $field) {
            $amounts[$field] = $this->math->sum(array_column($payments, $field));
        }
        $dates = array_keys($payments);
        sort($dates);
        $payer = ['legal_name' => $scope->legalName, 'tin' => $scope->tin, 'address' => $employer->employer['certificate_evidence']['address']];

        return [$payer, $identity, [
            'employer_review_id' => $employer->id,
            'authority_reference' => $employer->employer['certificate_evidence']['authority_reference'],
            'register_revision_ids' => $ids,
            'employment_classification' => array_key_first($classes),
            'pay_sheet_serial' => (string) array_key_first($serials),
            'reference' => implode(' · ', array_keys($references)),
            'payout_dates' => $dates, 'payout_from' => $dates[0], 'payout_through' => end($dates),
            'service_from' => $serviceFrom === [] ? null : min($serviceFrom),
            'service_through' => $serviceThrough === [] ? null : max($serviceThrough),
            'amounts' => $amounts,
        ]];
    }

    private function currentIdentity(HrEmployee $employee): HrEmployeeTaxIdentityRevision
    {
        $identity = $this->employeeIdentity->current($employee);
        if ($identity?->identity === null) {
            throw ValidationException::withMessages(['employee' => 'Record a reviewed tax identity for this employee in HR.']);
        }

        return $identity;
    }

    public function issueExternal(int $tenant, int $workspace, int $employee, int $actor, array $details, array $external, string $fingerprint, bool $replace, UploadedFile $pdf): PayrollApitCertificate
    {
        return $this->storeSigned($tenant, $workspace, $employee, $actor, $fingerprint, $replace, $pdf,
            function () use ($tenant, $workspace, $employee, $actor, $details, $external): array {
                // Posting holds a shared or exclusive tenant lock before writing payroll amounts.
                TenantModel::query()->lockForUpdate()->findOrFail($tenant, ['id']);
                $this->employees->employee($employee, $tenant, $workspace, lock: true);

                return $this->prepareExternal($tenant, $workspace, $employee, $actor, $details, $external);
            });
    }

    private function externalAmounts(array $amounts, string $remittedField): array
    {
        $gross = $this->math->sum([$amounts['taxable_cash'], $amounts['taxable_non_cash'], $amounts['tax_on_tax']]);
        $tax = $this->math->add($amounts['tax_on_tax'], $amounts['employee_withholding']);
        if (! $this->math->isPositive($this->math->add($gross, $amounts['excluded_benefits']))) {
            throw ValidationException::withMessages(['external.amounts.taxable_cash' => 'Enter documented paid remuneration or benefits. Zero tax is valid when remuneration was paid.']);
        }
        if ($this->math->compare($amounts['remitted'], $tax) > 0) {
            throw ValidationException::withMessages([$remittedField => 'Remitted tax cannot exceed the employee’s deductions plus employer-paid tax.']);
        }

        return array_map(fn (string $amount): string => $this->math->add('0', $amount), $amounts + [
            'gross_taxable_remuneration' => $gross, 'unmatched' => $this->math->sub($tax, $amounts['remitted']),
        ]);
    }

    private function requireExternalRegisterAccess(int $tenant, int $employee, string $start, string $tin, array $workspaces): void
    {
        if ($this->employmentEvidence->latestExternalRegisters($tenant, $start, $tin, $workspaces, outsideAccess: true, employeeId: $employee)->valid()) {
            throw ValidationException::withMessages(['coverage' => 'The issuer needs access to the workspace that reviewed the earlier payroll register.']);
        }
    }

    private function checkExternalRegisters(int $tenant, int $employee, string $start, string $tin, array $workspaces, int $identity, array $external, array $amounts): array
    {
        $payments = [];
        $ids = [];
        foreach ($this->employmentEvidence->latestExternalRegisters($tenant, $start, $tin, $workspaces, employeeId: $employee) as $revision) {
            $register = $this->openingEvidence->reviewedExternalRegister($revision->activeEvidence(), $identity);
            if ($register === null) {
                throw ValidationException::withMessages(['coverage' => 'Refresh the reviewed external payroll register before preparing the certificate.']);
            }
            foreach ($register['payments'] as $payment) {
                $date = $payment['payout_date'];
                $entry = $payment + ['reference' => $register['evidence_reference']];
                if ($date < $external['payout_from'] || $date > $external['payout_through'] || $payment['classification'] !== $external['employment_classification']
                    || (isset($payments[$date]) && $payments[$date] !== $entry)) {
                    throw ValidationException::withMessages(['coverage' => 'Reconcile the payout dates and employment classification with the reviewed external payroll register.']);
                }
                $payments[$date] = $entry;
            }
            $ids[] = $revision->id;
        }
        foreach (['taxable_cash', 'taxable_non_cash', 'tax_on_tax', 'excluded_benefits', 'employee_withholding'] as $field) {
            if ($this->math->compare($amounts[$field], $this->math->sum(array_column($payments, $field))) < 0) {
                throw ValidationException::withMessages(['coverage' => 'Include the amounts from the reviewed external payroll register in the certificate.']);
            }
        }

        return $ids;
    }

    private function certificateIdentity(array $identity, string $assessmentStart, array $amounts, array $details): array
    {
        if (! isset($identity['tin'])) {
            if (($identity['tin_not_required_year'] ?? null) !== (int) substr($assessmentStart, 0, 4)
                || blank($identity['tin_not_required_reference'] ?? null)) {
                throw ValidationException::withMessages(['employee' => 'Record a reviewed TIN or a documented reason a TIN is not required for this assessment year in HR.']);
            }
            if ($this->math->isPositive($amounts['employee_withholding']) || $this->math->isPositive($amounts['tax_on_tax']) || $this->math->isPositive($amounts['remitted'])) {
                throw ValidationException::withMessages(['employee' => 'Record the employee’s reviewed TIN in HR before issuing a certificate that includes deducted, employer-paid, or remitted APIT.']);
            }
        }
        if ($identity['identity_type'] === 'passport' && blank($details['passport_instruction_reference'] ?? null)) {
            throw ValidationException::withMessages(['passport_instruction_reference' => 'Record the IRD instruction for how to report this employee’s passport on the applicable T-10 form.']);
        }

        return Arr::only($identity, ['legal_name', 'tin', 'tin_not_required_year', 'tin_not_required_reference', 'identity_type', 'identity_number']);
    }

    private function checkServiceCoverage(array $review, array $details): void
    {
        if (($review['recorded_service_from'] !== null && $details['service_from'] > max($review['assessment_start'], $review['recorded_service_from']))
            || ($review['recorded_service_through'] !== null && $details['service_through'] < min($review['assessment_end'], $review['recorded_service_through']))) {
            throw ValidationException::withMessages(['service_from' => 'Include the verified service dates covered by the payroll in this assessment year.']);
        }
    }

    private function prepared(int $tenant, int $workspace, int $employee, array $workspaces, array $fields, int $identity, array $sources, ?array $external = null): array
    {
        $current = $this->currentForEmployer($tenant, $employee, $fields['assessment_start'], $fields['employer']['tin']);
        if ($current !== null && ! in_array($current->organization_unit_id, $workspaces, true)) {
            throw ValidationException::withMessages(['coverage' => 'The existing certificate is held in a workspace outside your access.']);
        }
        if ($external === null && isset($current?->evidence['external_payroll'])) {
            throw ValidationException::withMessages(['coverage' => 'Use external payroll preparation to replace a certificate that includes reviewed external payments.']);
        }
        $evidence = ['fields' => $fields, 'identity_revision_id' => $identity, 'sources' => $sources, 'replaces_id' => $current?->id];
        if ($external !== null) {
            $evidence['external_payroll'] = $external;
        }

        return [
            'worksheet' => $fields,
            'fingerprint' => hash_hmac('sha256', json_encode([$tenant, $workspace, $employee, $evidence], JSON_THROW_ON_ERROR), (string) config('app.key')),
            'replaces_number' => $current?->certificate_number,
            'evidence' => $evidence,
        ];
    }

    private function storeSigned(int $tenant, int $workspace, int $employee, int $actor, string $fingerprint, bool $replace, UploadedFile $pdf, callable $prepare): PayrollApitCertificate
    {
        try {
            $stored = $this->files->storeFile($tenant, 'payroll/apit-certificates', $pdf->getPathname(), $pdf->getClientOriginalName(),
                ['application/pdf'], self::MAX_PDF_KB * 1024);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['certificate' => $exception->getMessage()]);
        }

        try {
            return DB::transaction(function () use ($tenant, $workspace, $employee, $actor, $fingerprint, $replace, $stored, $prepare): PayrollApitCertificate {
                $prepared = $prepare();
                if (! hash_equals($prepared['fingerprint'], $fingerprint)) {
                    throw new ConflictHttpException('The certificate evidence changed. Prepare a fresh worksheet before uploading the signed certificate.');
                }
                if ($prepared['replaces_number'] !== null && ! $replace) {
                    throw ValidationException::withMessages(['replace' => 'Confirm that this certificate supersedes the current signed certificate.']);
                }
                if ($prepared['evidence']['replaces_id'] !== null) {
                    PayrollApitCertificate::query()->forTenant($tenant)
                        ->lockForUpdate()->findOrFail($prepared['evidence']['replaces_id'], ['id']);
                }
                if (PayrollApitCertificate::query()->forTenant($tenant)->where('file_checksum', $stored['checksum_sha256'])->exists()) {
                    throw new ConflictHttpException('This signed PDF is already recorded.');
                }

                return PayrollApitCertificate::query()->create([
                    'tenant_id' => $tenant,
                    'organization_unit_id' => $workspace,
                    'employee_id' => $employee,
                    'issued_by' => $actor,
                    'replaces_id' => $prepared['evidence']['replaces_id'],
                    'certificate_number' => 'T10-'.Str::ulid(),
                    'assessment_start' => $prepared['worksheet']['assessment_start'],
                    'signed_on' => $prepared['worksheet']['signed_on'],
                    'due_on' => $prepared['worksheet']['due_on'],
                    'evidence' => $prepared['evidence'],
                    'file_key' => $stored['object_key'],
                    'file_checksum' => $stored['checksum_sha256'],
                ])->refresh();
            }, attempts: 3);
        } catch (Throwable $failure) {
            $this->files->discardUnreferenced($tenant, $stored['object_key'], 'APIT certificate issue transaction failed.');

            throw $failure;
        }
    }

    public function records(int $tenant, int $workspace): Builder
    {
        return PayrollApitCertificate::query()->forTenant($tenant)->where('organization_unit_id', $workspace);
    }

    public function download(PayrollApitCertificate $record): StreamedResponse
    {
        $stream = $this->files->readStream($record->tenant_id, $record->file_key);

        return response()->streamDownload(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $record->certificate_number.'.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function recordDelivery(int $tenant, int $workspace, int $id, int $actor, array $delivery): PayrollApitCertificate
    {
        return DB::transaction(function () use ($tenant, $workspace, $id, $actor, $delivery): PayrollApitCertificate {
            $record = $this->records($tenant, $workspace)->lockForUpdate()->findOrFail($id);
            if ($record->row_version !== (int) $delivery['expected_version'] || $record->delivered_on !== null || $record->replacement()->exists()) {
                throw new ConflictHttpException('This certificate already has a delivery record or has been superseded. Refresh the list.');
            }
            $today = $this->timezones->todayDateString($tenant, $workspace);
            if ($delivery['delivered_on'] < $record->signed_on->toDateString() || $delivery['delivered_on'] > $today) {
                throw ValidationException::withMessages(['delivered_on' => 'Enter the actual delivery date, from the signing date through today.']);
            }
            $record->update(Arr::only($delivery, ['delivered_on', 'delivery_method', 'delivery_reference']) + [
                'delivered_by' => $actor,
                'delivery_recorded_at' => now(),
                'row_version' => $record->row_version + 1,
            ]);

            return $record;
        }, attempts: 3);
    }

    public function summary(PayrollApitCertificate $record): array
    {
        $evidence = $record->evidence;
        $fields = $evidence['fields'];

        return [
            'id' => $record->id,
            'row_version' => $record->row_version,
            'certificate_number' => $record->certificate_number,
            'employee_name' => $fields['employee']['legal_name'],
            'employer_name' => $fields['employer']['legal_name'],
            'assessment_start' => $fields['assessment_start'],
            'assessment_end' => $fields['assessment_end'],
            'signed_on' => $record->signed_on->toDateString(),
            'due_on' => $record->due_on->toDateString(),
            'delivered_on' => $record->delivered_on?->toDateString(),
            'delivery_method' => $record->delivery_method?->value,
            'delivery_reference' => $record->delivery_reference,
            'superseded' => (bool) $record->replacement_exists,
            'external_source' => isset($evidence['external_payroll'])
                ? Arr::only($evidence['external_payroll'], ['reference', 'payout_from', 'payout_through', 'remittance_reference']) : null,
        ];
    }

    private function currentForEmployer(int $tenant, int $employee, string $assessmentStart, string $tin): ?PayrollApitCertificate
    {
        $candidates = PayrollApitCertificate::query()->forTenant($tenant)->where('employee_id', $employee)
            ->where('assessment_start', $assessmentStart)->whereDoesntHave('replacement');
        foreach ($candidates->lazyByIdDesc(100) as $candidate) {
            if ($candidate->evidence['fields']['employer']['tin'] === $tin) {
                return $candidate;
            }
        }

        return null;
    }

    private function certificateDueDate(array $details, string $start, string $end, bool $allowServiceOutsideYear = false): string
    {
        if (! $allowServiceOutsideYear && ($details['service_from'] < $start || $details['service_through'] > $end)) {
            throw ValidationException::withMessages(['service_from' => 'Keep the verified period of service within this assessment year.']);
        }
        $cessation = $details['cessation_date'];
        if ($cessation !== null) {
            if ($cessation < max($start, $details['service_through']) || $cessation > $end || $details['signed_on'] < $cessation) {
                throw ValidationException::withMessages(['cessation_date' => 'Use the verified date employment ended, within this assessment year and by the signing date.']);
            }

            return CarbonImmutable::parse($cessation)->addDays(30)->toDateString();
        }
        if ($details['signed_on'] <= $end) {
            throw ValidationException::withMessages(['signed_on' => 'Use a date after the assessment year closes, or record the employee’s verified cessation date for an earlier certificate.']);
        }

        return CarbonImmutable::parse($end)->addMonthNoOverflow()->endOfMonth()->toDateString();
    }
}
