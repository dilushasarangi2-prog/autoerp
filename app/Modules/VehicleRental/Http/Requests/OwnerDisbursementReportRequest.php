<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\OwnerAccountGrouping;
use Modules\VehicleRental\Enums\OwnerReportType;
use Modules\VehicleRental\Enums\RentalBalanceStatus;

final class OwnerDisbursementReportRequest extends TenantScopedRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $merges = [];
        foreach (['supplier_id', 'owner_agreement_id', 'vehicle_id', 'wht_rate', 'report_type'] as $field) {
            if ($this->has($field) && is_string($this->input($field)) && trim($this->input($field)) === '') {
                $merges[$field] = null;
            }
        }

        if ($merges !== []) {
            $this->merge($merges);
        }
    }

    public function rules(): array
    {
        return [
            'start_date' => ['required', 'date_format:'.AgreementFields::DATE_FORMAT],
            'end_date' => ['required', 'date_format:'.AgreementFields::DATE_FORMAT, 'after_or_equal:start_date'],
            'supplier_id' => ['required_if:report_type,'.OwnerReportType::OwnerCopy->value, 'nullable', 'integer', 'min:1'],
            'owner_agreement_id' => ['nullable', 'integer', 'min:1'],
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'group_by' => [
                'nullable', 'prohibited_unless:report_type,'.OwnerReportType::BalanceReview->value.','.OwnerReportType::OwnerCopy->value,
                Rule::enum(OwnerAccountGrouping::class),
            ],
            'balance_status' => ['nullable', 'prohibited_unless:report_type,'.OwnerReportType::BalanceReview->value, Rule::enum(RentalBalanceStatus::class)->except(RentalBalanceStatus::Receivable)],
            'page' => ['nullable', 'integer', 'min:1'],
            'wht_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'report_type' => ['nullable', Rule::enum(OwnerReportType::class)],
        ];
    }

    public function messages(): array
    {
        return ['supplier_id.required_if' => 'Select one owner to generate a statement.'];
    }

    public function context(): AgreementContext
    {
        if ($this->organizationUnitId() === null || $this->currentUserId() === null) {
            throw ValidationException::withMessages(['context' => ['Select an organization and sign in before using Rental.']]);
        }

        return new AgreementContext($this->tenantId(), (int) $this->organizationUnitId(), (int) $this->currentUserId());
    }
}
