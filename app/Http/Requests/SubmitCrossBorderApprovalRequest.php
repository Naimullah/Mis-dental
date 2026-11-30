<?php

namespace App\Http\Requests;

use App\Services\Clinics\CrossBorderApprovals;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A new request. Status, requester, approver and ownership are set by the server only. */
class SubmitCrossBorderApprovalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['purpose', 'legal_basis_ref'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => SafeText::normalize($this->input($field))]);
            }
        }
    }

    public function rules(): array
    {
        $country = ['bail', 'required', 'string', 'size:2', Rule::exists('countries', 'iso2')->where('is_active', true)];
        $time = ['required', 'string', 'date_format:'.CrossBorderApprovals::LOCAL_FORMAT];

        return [
            'source_country_code' => $country,
            'destination_country_code' => [...$country, 'different:source_country_code'],
            'purpose' => ['bail', 'required', 'string', 'max:500', SafeText::rule()],
            'legal_basis_ref' => ['bail', 'required', 'string', 'max:160', SafeText::rule()],
            'valid_from' => $time,
            'valid_to' => $time,
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'approval_status' => ['missing'],
            'requested_by' => ['missing'],
            'approved_by' => ['missing'],
            'created_at' => ['missing'],
        ];
    }
}
