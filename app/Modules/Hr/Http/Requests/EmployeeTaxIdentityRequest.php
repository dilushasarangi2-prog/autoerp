<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Hr\Enums\EmployeeTaxIdentityType;

final class EmployeeTaxIdentityRequest extends TenantScopedRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        if (is_string($this->input('identity_number'))) {
            $this->merge(['identity_number' => strtoupper(trim($this->input('identity_number')))]);
        }
    }

    public function rules(): array
    {
        if ($this->routeIs('*.tax-identity.withdraw')) {
            return [
                'expected_version' => ['required', 'integer', 'min:1'],
                'reason' => ['required', 'string', 'max:500'],
            ];
        }
        if (! $this->isMethod('PUT')) {
            return [];
        }

        return [
            'expected_version' => ['required', 'integer', 'min:0'],
            'legal_name' => ['required', 'string', 'max:255'],
            'tin' => ['nullable', 'required_without_all:tin_not_required_year,tin_not_required_reference', 'prohibits:tin_not_required_year,tin_not_required_reference', 'string', 'regex:/\A[0-9]{9}\z/'],
            'tin_not_required_year' => ['nullable', 'required_with:tin_not_required_reference', 'integer', 'digits:4'],
            'tin_not_required_reference' => ['nullable', 'required_with:tin_not_required_year', 'string', 'max:150'],
            'identity_type' => ['required', Rule::enum(EmployeeTaxIdentityType::class)],
            'identity_number' => ['required', 'string', match ($this->input('identity_type')) {
                EmployeeTaxIdentityType::NationalIdentityCard->value => 'regex:/\A(?:[0-9]{12}|[0-9]{9}[VQX])\z/',
                default => 'regex:/\A[A-Z0-9]{1,25}\z/',
            }],
            'evidence_reference' => ['required', 'string', 'max:150'],
            'reviewed' => ['required', 'accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'tin.regex' => 'Enter the nine-digit TIN from the Inland Revenue Department.',
            'tin.required_without_all' => 'Enter the employee TIN or document why a TIN is not required for the assessment year.',
            'tin.prohibits' => 'Record the employee TIN or a review of why it is not required.',
            'tin_not_required_year.required_with' => 'Enter the four-digit start year of the assessment.',
            'tin_not_required_reference.required_with' => 'Record the basis and source of the review that confirms a TIN is not required.',
            'identity_number.regex' => 'Enter the document number as printed, using letters and digits without spaces.',
            'reviewed.accepted' => 'Confirm that you checked the details against the source documents.',
        ];
    }
}
