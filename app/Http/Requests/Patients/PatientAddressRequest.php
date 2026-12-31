<?php

namespace App\Http\Requests\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Patients\PatientAddress;
use App\Policies\PatientAddressPolicy;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Save (POST) takes the address fields; ending one (PATCH) takes none. Any other field is refused: clinic, patient,
 * country and dates come from the route, the chosen area and the server.
 */
final class PatientAddressRequest extends FormRequest
{
    public function authorize(PatientAddressPolicy $policy): bool
    {
        $branch = $this->route('branch');

        return $branch instanceof ClinicBranch && $policy->create($this->user(), $branch);
    }

    protected function prepareForValidation(): void
    {
        abort_if(array_diff_key($this->except('_method', '_token'), $this->rules()) !== [], 422);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        if (! $this->isMethod('POST')) {
            return [];
        }
        $optional = ['nullable', 'string', 'max:160', SafeText::rule()];

        return [
            'address_type' => ['required', Rule::in(PatientAddress::TYPES)],
            'administrative_area_id' => ['required', 'integer', 'min:1'],
            'city_or_locality' => ['required', 'string', 'max:160', SafeText::rule()],
            'street_address' => ['required', 'string', 'max:1000', SafeText::rule()],
            'neighborhood' => $optional,
            'landmark' => $optional,
            'postal_code' => ['nullable', 'string', 'max:40', SafeText::rule()],
        ];
    }
}
