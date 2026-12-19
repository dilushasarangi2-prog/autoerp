<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Payroll\Enums\ApitCertificateDeliveryMethod;
use Modules\Payroll\Models\PayrollApitCertificatePublication;
use Modules\User\Constants\UserStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollApitCertificatePortal
{
    public function __construct(
        private readonly PayrollApitCertificateIssuance $certificates,
        private readonly TimezoneResolverInterface $timezones,
        private readonly PayrollTaxDocumentRecipient $recipients,
    ) {}

    public function publish(int $tenant, int $workspace, int $certificate, int $actor, int $recipient, int $version): PayrollApitCertificatePublication
    {
        return DB::transaction(function () use ($tenant, $workspace, $certificate, $actor, $recipient, $version): PayrollApitCertificatePublication {
            $records = $this->certificates->records($tenant, $workspace);
            $employeeId = (clone $records)->findOrFail($certificate, ['employee_id'])->employee_id;
            $employee = $this->recipients->employee($tenant, $recipient, lock: true);
            if ($employee?->id !== $employeeId) {
                throw new ConflictHttpException('The employee’s linked sign-in account changed or is unavailable. Reload the register.');
            }

            $record = $records->lockForUpdate()->findOrFail($certificate);
            if ($record->row_version !== $version || $record->replacement()->lockForUpdate()->first(['id']) !== null) {
                throw new ConflictHttpException('The certificate changed or was superseded. Reload the register.');
            }

            return $record->publications()->where('recipient_id', $recipient)->lockForUpdate()->first()
                ?? $record->publications()->create(['recipient_id' => $recipient, 'tenant_id' => $tenant, 'published_by' => $actor])->refresh();
        }, attempts: 3);
    }

    public function visibleTo(int $tenant, int $recipient): Builder
    {
        $employee = $this->recipients->employee($tenant, $recipient);

        return PayrollApitCertificatePublication::query()->forTenant($tenant)->where('recipient_id', $recipient)
            ->whereHas('certificate', static fn (Builder $records) => $records->where('employee_id', $employee?->id)
                ->whereHas('employee', static fn (Builder $employees) => $employees->where('user_id', $recipient)
                    ->whereNull('deleted_at')->whereRelation('user', 'status', UserStatus::ACTIVE)));
    }

    public function acknowledge(int $tenant, int $recipient, int $id, int $version): void
    {
        DB::transaction(function () use ($tenant, $recipient, $id, $version): void {
            $employee = $this->recipients->employee($tenant, $recipient, lock: true) ?? abort(404);
            $publication = PayrollApitCertificatePublication::query()->forTenant($tenant)->where('recipient_id', $recipient)->findOrFail($id);
            $record = $publication->certificate()->where('employee_id', $employee->id)->lockForUpdate()->firstOrFail();
            $publication = $record->publications()->where('recipient_id', $recipient)->lockForUpdate()->findOrFail($id);
            if ($publication->acknowledged_at !== null) {
                return;
            }
            if ($publication->row_version !== $version || $record->replacement()->lockForUpdate()->first(['id']) !== null) {
                throw new ConflictHttpException('This certificate changed or has been superseded. Reload your certificates.');
            }

            $receivedAt = now();
            $receivedOn = $receivedAt->copy()->setTimezone($this->timezones->resolve($tenant, $record->organization_unit_id))->toDateString();
            $publication->update(['acknowledged_at' => $receivedAt, 'acknowledged_on' => $receivedOn, 'row_version' => $version + 1]);
            if ($record->delivered_on === null) {
                $this->certificates->recordDelivery($tenant, $record->organization_unit_id, $record->id, $recipient, [
                    'expected_version' => $record->row_version,
                    'delivered_on' => $receivedOn,
                    'delivery_method' => ApitCertificateDeliveryMethod::SecureDigital->value,
                    'delivery_reference' => 'Employee acknowledged receipt in AutoERP ('.$record->certificate_number.').',
                ]);
            }
        }, attempts: 3);
    }

    public function summary(PayrollApitCertificatePublication $publication): array
    {
        $record = $publication->certificate;
        $fields = $record->evidence['fields'];

        return [
            'id' => $publication->id,
            'row_version' => $publication->row_version,
            'certificate_number' => $record->certificate_number,
            'employer_name' => $fields['employer']['legal_name'],
            'assessment_start' => $fields['assessment_start'],
            'assessment_end' => $fields['assessment_end'],
            'signed_on' => $record->signed_on->toDateString(),
            'acknowledged_on' => $publication->acknowledged_on?->toDateString(),
            'superseded' => (bool) $record->replacement_exists,
        ];
    }
}
