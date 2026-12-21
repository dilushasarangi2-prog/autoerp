<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\CustomerAccountGrouping;
use Modules\VehicleRental\Enums\CustomerReportType;
use Modules\VehicleRental\Enums\RentalBalanceStatus;

final class CustomerAccountReportRequest extends TenantScopedRequest
{
    public function rules(): array
    {
        return [
            'report_type' => ['required', Rule::enum(CustomerReportType::class)],
            'start_date' => ['required', 'date_format:'.AgreementFields::DATE_FORMAT],
            'end_date' => ['required', 'date_format:'.AgreementFields::DATE_FORMAT, 'after_or_equal:start_date'],
            'customer_id' => ['required_if:report_type,'.CustomerReportType::Statement->value, 'nullable', 'integer', 'min:1'],
            'agreement_id' => ['nullable', 'integer', 'min:1'],
            'group_by' => ['nullable', Rule::enum(CustomerAccountGrouping::class)],
            'carried_only' => ['nullable', 'prohibited_unless:report_type,'.CustomerReportType::BalanceReview->value, 'boolean'],
            'balance_status' => [
                'nullable', 'prohibited_unless:report_type,'.CustomerReportType::BalanceReview->value,
                Rule::enum(RentalBalanceStatus::class)->except(RentalBalanceStatus::Payable),
            ],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return ['customer_id.required_if' => 'Select one customer to generate a statement.'];
    }

    public function context(): AgreementContext
    {
        if ($this->organizationUnitId() === null || $this->currentUserId() === null) {
            throw ValidationException::withMessages(['context' => ['Select an organization and sign in before using Rental.']]);
        }

        return new AgreementContext($this->tenantId(), (int) $this->organizationUnitId(), (int) $this->currentUserId());
    }
}
