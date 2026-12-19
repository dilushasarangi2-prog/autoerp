<?php

declare(strict_types=1);

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Payroll\Enums\ApitCertificateDeliveryMethod;
use Modules\Payroll\Enums\ApitEmploymentClassification;
use Modules\Payroll\Http\Requests\PayrollRequest;
use Modules\Payroll\Models\PayrollApitCertificate;
use Modules\Payroll\Services\PayrollApitCertificateIssuance;
use Modules\Payroll\Services\PayrollApitCertificatePortal;
use Modules\User\Constants\UserStatus;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PayrollApitCertificateIssuanceController
{
    public function __construct(
        private readonly PayrollApitCertificateIssuance $certificates,
        private readonly PayrollApitCertificatePortal $portal,
    ) {}

    public function prepare(PayrollRequest $request, int $id): JsonResponse
    {
        $details = $this->details($request->validate($this->rules()));
        $result = DB::transaction(fn (): array => $this->certificates->prepare(
            $this->certificates->anchor($request->tenantId(), $this->workspace($request), $id), (int) $request->currentUserId(), $details,
        ));

        return $this->privateJson(['data' => Arr::except($result, ['evidence'])]);
    }

    public function issue(PayrollRequest $request, int $id): JsonResponse
    {
        $values = $request->validate($this->rules() + $this->uploadRules());
        $record = $this->certificates->issue(
            $this->certificates->anchor($request->tenantId(), $this->workspace($request), $id), (int) $request->currentUserId(),
            $this->details($values), $values['fingerprint'], $request->boolean('replace'), $request->file('certificate'),
        );

        return $this->privateJson(['data' => $this->certificates->summary($record)], 201);
    }

    public function externalEmployees(PayrollRequest $request, EmployeeQueryService $employees): JsonResponse
    {
        $values = $request->validate(['search' => ['nullable', 'string', 'max:100']]);

        return $this->privateJson($employees->lookupWorkspaceIdentity($request->tenantId(), $this->workspace($request),
            trim($values['search'] ?? ''), $request->perPage()));
    }

    public function prepareExternal(PayrollRequest $request): JsonResponse
    {
        $values = $request->validate($this->rules() + $this->externalRules());
        $result = DB::transaction(fn (): array => $this->certificates->prepareExternal($request->tenantId(), $this->workspace($request),
            (int) $values['employee_id'], (int) $request->currentUserId(), $this->details($values), $this->externalEvidence($values)));

        return $this->privateJson(['data' => Arr::except($result, ['evidence'])]);
    }

    public function issueExternal(PayrollRequest $request): JsonResponse
    {
        $values = $request->validate($this->rules() + $this->externalRules() + $this->uploadRules());
        $record = $this->certificates->issueExternal($request->tenantId(), $this->workspace($request), (int) $values['employee_id'],
            (int) $request->currentUserId(), $this->details($values), $this->externalEvidence($values), $values['fingerprint'],
            $request->boolean('replace'), $request->file('certificate'));

        return $this->privateJson(['data' => $this->certificates->summary($record)], 201);
    }

    public function historicalDraft(PayrollRequest $request, int $employerId, int $employeeId): JsonResponse
    {
        $draft = DB::transaction(fn (): array => $this->certificates->historicalDraft($request->tenantId(), $this->workspace($request),
            $employerId, $employeeId, (int) $request->currentUserId()));

        return $this->privateJson(['data' => $draft]);
    }

    public function prepareHistorical(PayrollRequest $request, int $employerId, int $employeeId): JsonResponse
    {
        $input = $request->validate($this->rules() + $this->historicalRules());
        $result = DB::transaction(fn (): array => $this->certificates->prepareHistorical($request->tenantId(), $this->workspace($request),
            $employerId, $employeeId, (int) $request->currentUserId(), $this->details($input), $input));

        return $this->privateJson(['data' => Arr::except($result, ['evidence'])]);
    }

    public function issueHistorical(PayrollRequest $request, int $employerId, int $employeeId): JsonResponse
    {
        $input = $request->validate($this->rules() + $this->historicalRules() + $this->uploadRules());
        $record = $this->certificates->issueHistorical($request->tenantId(), $this->workspace($request), $employerId, $employeeId,
            (int) $request->currentUserId(), $this->details($input), $input, $input['fingerprint'], $request->boolean('replace'), $request->file('certificate'));

        return $this->privateJson(['data' => $this->certificates->summary($record)], 201);
    }

    public function index(PayrollRequest $request): JsonResponse
    {
        $values = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $search = $values['search'] ?? null;
        $rows = $this->certificates->records($request->tenantId(), $this->workspace($request))->withExists('replacement')
            ->with([
                'employee:id,user_id,deleted_at',
                'employee.user' => static fn ($users) => $users->where('status', UserStatus::ACTIVE)->select('id', 'email'),
                'publications:id,certificate_id,recipient_id,acknowledged_on',
            ])
            ->when($search !== null, fn (Builder $records) => $records->where(fn (Builder $query) => $query
                ->whereLike('certificate_number', "%$search%")
                ->orWhereHas('employee', fn (Builder $employee) => $employee->where(fn (Builder $identity) => $identity
                    ->whereLike('employee_number', "%$search%")->orWhereLike('display_name', "%$search%")))))
            ->orderByDesc('id')->paginate($request->perPage())->through($this->registerEntry(...));

        return $this->privateJson($rows);
    }

    public function download(PayrollRequest $request, int $id): StreamedResponse
    {
        $record = $this->certificates->records($request->tenantId(), $this->workspace($request))->findOrFail($id);

        return $this->certificates->download($record);
    }

    public function publish(PayrollRequest $request, int $id): JsonResponse
    {
        $values = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'recipient_id' => ['required', 'integer', 'min:1'],
        ]);
        $publication = $this->portal->publish($request->tenantId(), $this->workspace($request), $id,
            (int) $request->currentUserId(), (int) $values['recipient_id'], (int) $values['expected_version']);

        return $this->privateJson(['data' => ['acknowledged_on' => $publication->acknowledged_on?->toDateString()]]);
    }

    public function deliver(PayrollRequest $request, int $id): JsonResponse
    {
        $values = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'delivered_on' => ['required', 'date_format:Y-m-d'],
            'delivery_method' => ['required', Rule::enum(ApitCertificateDeliveryMethod::class)],
            'delivery_reference' => ['required', 'string', 'max:200'],
        ]);
        $record = $this->certificates->recordDelivery($request->tenantId(), $this->workspace($request), $id, (int) $request->currentUserId(), $values);

        return $this->privateJson(['data' => $this->certificates->summary($record)]);
    }

    private function rules(): array
    {
        return [
            'service_from' => ['required', 'date_format:Y-m-d'],
            'service_through' => ['required', 'date_format:Y-m-d', 'after_or_equal:service_from'],
            'cessation_date' => ['nullable', 'date_format:Y-m-d'],
            'cessation_reference' => ['required_with:cessation_date', 'nullable', 'string', 'max:120'],
            'signed_on' => ['required', 'date_format:Y-m-d'],
            'form_reference' => ['required', 'string', 'max:120'],
            'passport_instruction_reference' => ['nullable', 'string', 'max:150'],
        ];
    }

    private function uploadRules(): array
    {
        return [
            'fingerprint' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'replace' => ['sometimes', 'accepted'],
            'signed_and_checked' => ['required', 'accepted'],
            'certificate' => ['required', 'file', 'mimetypes:application/pdf', 'max:'.PayrollApitCertificateIssuance::MAX_PDF_KB],
        ];
    }

    private function externalRules(): array
    {
        $money = ['required', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,2})?\z/'];

        return [
            'employee_id' => ['required', 'integer', 'min:1'],
            'external' => ['required', 'array:employer_tin,employment_classification,pay_sheet_serial,reference,payout_from,payout_through,remittance_reference,reviewed,amounts'],
            'external.employer_tin' => ['required', 'string', 'regex:/\A[0-9]{9}\z/'],
            'external.employment_classification' => ['required', Rule::enum(ApitEmploymentClassification::class)],
            'external.pay_sheet_serial' => ['required', 'string', 'max:60'],
            'external.reference' => ['required', 'string', 'max:200'],
            'external.payout_from' => ['required', 'date_format:Y-m-d'],
            'external.payout_through' => ['required', 'date_format:Y-m-d', 'after_or_equal:external.payout_from'],
            'external.remittance_reference' => ['nullable', 'string', 'max:200'],
            'external.reviewed' => ['required', 'accepted'],
            'external.amounts' => ['required', 'array:taxable_cash,taxable_non_cash,tax_on_tax,excluded_benefits,employee_withholding,arrears_credit,remitted'],
            'external.amounts.taxable_cash' => $money,
            'external.amounts.taxable_non_cash' => $money,
            'external.amounts.tax_on_tax' => $money,
            'external.amounts.excluded_benefits' => $money,
            'external.amounts.employee_withholding' => $money,
            'external.amounts.arrears_credit' => $money,
            'external.amounts.remitted' => $money,
        ];
    }

    private function historicalRules(): array
    {
        $money = ['required', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,2})?\z/'];

        return [
            'remitted' => $money,
            'arrears_credit' => $money,
            'remittance_reference' => ['nullable', 'string', 'max:200'],
            'arrears_credit_reference' => ['nullable', 'string', 'max:200'],
            'register_checked' => ['required', 'accepted'],
        ];
    }

    private function externalEvidence(array $values): array
    {
        $external = $values['external'];
        $external['reviewed'] = true;
        $external['remittance_reference'] ??= null;
        ksort($external['amounts']);
        ksort($external);

        return $external;
    }

    private function registerEntry(PayrollApitCertificate $record): array
    {
        $employee = $record->employee;
        $account = $employee->trashed() ? null : $employee->user;
        $publication = $account === null ? null : $record->publications->firstWhere('recipient_id', $account->id);

        return $this->certificates->summary($record) + [
            'portal_recipient' => $account === null ? null : [
                'id' => $account->id,
                'email' => $account->email,
                'published' => $publication !== null,
                'acknowledged_on' => $publication?->acknowledged_on?->toDateString(),
            ],
        ];
    }

    private function details(array $values): array
    {
        return [
            'service_from' => $values['service_from'],
            'service_through' => $values['service_through'],
            'cessation_date' => $values['cessation_date'] ?? null,
            'cessation_reference' => isset($values['cessation_date']) ? $values['cessation_reference'] : null,
            'signed_on' => $values['signed_on'],
            'form_reference' => $values['form_reference'],
            'passport_instruction_reference' => $values['passport_instruction_reference'] ?? null,
        ];
    }

    private function privateJson(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }

    private function workspace(PayrollRequest $request): int
    {
        return $request->organizationUnitId() ?? abort(403, 'Select the issuing workspace.');
    }
}
