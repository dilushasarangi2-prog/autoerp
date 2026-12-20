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
use Modules\VehicleRental\Enums\AgreementAdjustmentCategory;
use Modules\VehicleRental\Enums\AgreementAdjustmentPartyScope;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;

final class AgreementAdjustmentRequest extends TenantScopedRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $merges = [];
        foreach (['reason', 'search', 'category', 'adjustment_type', 'status', 'kind', 'party_scope', 'business_date', 'correlation_group_id'] as $field) {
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
        if ($this->isMethod('GET')) {
            return [
                'agreement_id' => ['nullable', 'integer', 'min:1'],
                'kind' => ['nullable', 'string', 'in:customer,owner,both'],
                'party_scope' => ['nullable', 'string', Rule::enum(AgreementAdjustmentPartyScope::class)],
                'running_chart_id' => ['nullable', 'integer', 'min:1'],
                'vehicle_use_id' => ['nullable', 'integer', 'min:1'],
                'vehicle_id' => ['nullable', 'integer', 'min:1'],
                'driver_employee_id' => ['nullable', 'integer', 'min:1'],
                'incident_id' => ['nullable', 'integer', 'min:1'],
                'correlation_group_id' => ['nullable', 'string', 'max:36'],
                'status' => ['nullable', 'string', Rule::enum(AgreementAdjustmentStatus::class)],
                'search' => ['nullable', 'string', 'max:255'],
            ];
        }

        if ($this->isMethod('POST') && str_ends_with($this->path(), 'void')) {
            return [
                'expected_version' => ['required', 'integer', 'min:1'],
                'reason' => ['required', 'string', 'min:3', 'max:1000'],
            ];
        }

        $isBoth = $this->input('party_scope') === AgreementAdjustmentPartyScope::Both->value;

        return [
            'expected_version' => ['sometimes', 'integer', 'min:1'],
            'party_scope' => ['nullable', Rule::enum(AgreementAdjustmentPartyScope::class)],
            'customer_agreement_id' => $isBoth
                ? ['nullable', 'integer', 'min:1']
                : ['required_without_all:owner_agreement_id,running_chart_id', 'nullable', 'integer', 'min:1', 'prohibits:owner_agreement_id'],
            'owner_agreement_id' => $isBoth
                ? ['nullable', 'integer', 'min:1']
                : ['required_without_all:customer_agreement_id,running_chart_id', 'nullable', 'integer', 'min:1', 'prohibits:customer_agreement_id'],
            'running_chart_id' => ['nullable', 'integer', 'min:1'],
            'vehicle_use_id' => ['nullable', 'integer', 'min:1'],
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'driver_employee_id' => ['nullable', 'integer', 'min:1'],
            'incident_id' => ['nullable', 'integer', 'min:1'],
            'business_date' => ['nullable', 'date_format:Y-m-d'],
            'invoice_id' => ['prohibited'],
            'adjustment_type' => $isBoth ? ['nullable', Rule::enum(AgreementAdjustmentType::class)] : ['required', Rule::enum(AgreementAdjustmentType::class)],
            'category' => $isBoth ? ['nullable', Rule::enum(AgreementAdjustmentCategory::class)] : ['required', Rule::enum(AgreementAdjustmentCategory::class)],
            'amount' => $isBoth ? ['nullable', 'numeric', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'gt:0'] : ['required', 'numeric', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'gt:0'],
            'reason' => $isBoth ? ['nullable', 'string', 'min:3', 'max:1000'] : ['required', 'string', 'min:3', 'max:1000'],
            'customer' => ['nullable', 'array'],
            'customer.adjustment_type' => ['nullable', Rule::enum(AgreementAdjustmentType::class)],
            'customer.category' => ['nullable', Rule::enum(AgreementAdjustmentCategory::class)],
            'customer.amount' => ['nullable', 'numeric', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'gt:0'],
            'customer.reason' => ['nullable', 'string', 'min:3', 'max:1000'],
            'owner' => ['nullable', 'array'],
            'owner.adjustment_type' => ['nullable', Rule::enum(AgreementAdjustmentType::class)],
            'owner.category' => ['nullable', Rule::enum(AgreementAdjustmentCategory::class)],
            'owner.amount' => ['nullable', 'numeric', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'gt:0'],
            'owner.reason' => ['nullable', 'string', 'min:3', 'max:1000'],
        ];
    }

    public function context(): AgreementContext
    {
        if ($this->organizationUnitId() === null || $this->currentUserId() === null) {
            throw ValidationException::withMessages(['context' => ['Select an organization and sign in before using Rental.']]);
        }

        return new AgreementContext($this->tenantId(), $this->organizationUnitId(), $this->currentUserId());
    }

    public function expectedVersion(): int
    {
        if (! $this->filled('expected_version')) {
            throw ValidationException::withMessages(['expected_version' => ['Reload the record and supply its current version.']]);
        }

        return (int) $this->input('expected_version');
    }
}
