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
use Modules\VehicleRental\Enums\AgreementStatus;

final class AgreementRequest extends TenantScopedRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $merges = [];
        foreach (['reason', 'search', 'status', 'due_date', 'target_invoice_id', 'idempotency_key'] as $field) {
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
        $rules = [
            'expected_version' => ['sometimes', 'required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:'.AgreementFields::NOTES_LENGTH],
            'search' => ['nullable', 'string', 'max:255'],
            'row_version' => ['prohibited'],
            'actor_id' => ['prohibited'],
            'activated_at' => ['prohibited'],
            'closed_at' => ['prohibited'],
        ];

        if ($this->isMethod('get') || $this->isMethod('delete')) {
            $rules['status'] = ['nullable', 'string', Rule::enum(AgreementStatus::class)];
        } else {
            $rules['status'] = ['prohibited'];
        }

        if ($this->isMethod('post') && str_ends_with($this->path(), '/financial-adjustments')) {
            $rules += [
                'expected_version' => ['required', 'integer', 'min:'.AgreementFields::INITIAL_VERSION],
                'adjustment_type' => ['required', 'string', 'in:credit_note,debit_note'],
                'category' => ['sometimes', 'nullable', 'string', 'max:64'],
                'amount' => ['required', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'numeric', 'gt:0'],
                'reason' => ['required', 'string', 'max:'.AgreementFields::NOTES_LENGTH],
                'invoice_date' => ['required', 'date_format:'.AgreementFields::DATE_FORMAT],
                'due_date' => ['nullable', 'date_format:'.AgreementFields::DATE_FORMAT, 'after_or_equal:invoice_date'],
                'exchange_rate' => ['required', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'numeric', 'gt:0'],
                'target_invoice_id' => ['nullable', 'integer', 'min:1'],
                'idempotency_key' => ['nullable', 'string', 'max:120'],
            ];
        } elseif ($this->isMethod('post') && (str_contains($this->path(), '/base-charges') || str_contains($this->path(), '/charges'))) {
            $isVoid = str_ends_with($this->path(), '/void');
            $isUsage = str_contains($this->path(), '/charges');
            $isMileage = str_ends_with($this->path(), '/charges/mileage');
            $isReissue = str_ends_with($this->path(), '/reissue');

            $rules += [
                'expected_version' => ['required', 'integer', 'min:'.AgreementFields::INITIAL_VERSION],
            ];
            if ($isUsage) {
                $rules['expected_chart_version'] = ['required', 'integer', 'min:'.AgreementFields::INITIAL_VERSION];
            }
            if ($isVoid) {
                $rules['expected_charge_version'] = ['required', 'integer', 'min:'.AgreementFields::INITIAL_VERSION];
                $rules['reason'] = ['required', 'string', 'max:'.AgreementFields::NOTES_LENGTH];
            } else {
                $rules['invoice_date'] = ['required', 'date_format:'.AgreementFields::DATE_FORMAT];
                $rules['due_date'] = ['nullable', 'date_format:'.AgreementFields::DATE_FORMAT, 'after_or_equal:invoice_date'];
                $rules['exchange_rate'] = ['required', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'numeric', 'gt:0'];
                if (! $isUsage && ! $isReissue) {
                    $rules['from'] = ['sometimes', 'date_format:'.AgreementFields::DATE_FORMAT];
                    $rules['until'] = ['sometimes', 'date_format:'.AgreementFields::DATE_FORMAT];
                    $rules['policy'] = ['sometimes', 'string', 'max:64'];
                } elseif ($isMileage) {
                    $rules['policy'] = ['required', 'string', 'max:64'];
                    $rules['expected_pool_head'] = ['required', 'integer', 'min:-1'];
                    $rules['expected_timezone'] = ['required', 'string'];
                } elseif ($isUsage && ! $isReissue) {
                    $rules['policy'] = ['required', 'string', 'max:64'];
                    $rules['component'] = ['required', 'string', 'max:64'];
                }
            }
        }

        return $rules;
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

        return (int) $this->validated('expected_version');
    }
}
