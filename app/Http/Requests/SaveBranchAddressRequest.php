<?php

namespace App\Http\Requests;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveBranchAddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if ($actor === null || ! $actor->is_active) {
            return false;
        }

        if ($actor->scope === 'platform') {
            return $actor->can(Permission::MANAGE_BRANCH_ADDRESSES);
        }

        $branch = $this->route('branch');

        return $branch instanceof ClinicBranch
            && in_array(
                Permission::MANAGE_BRANCH_ADDRESSES_SCOPED,
                app(BranchMembershipAccess::class)->permissions($actor, $branch),
                true,
            );
    }

    /**
     * Normalize address text before validation.
     */
    protected function prepareForValidation(): void
    {
        $fields = [
            'address_type',
            'city_or_locality',
            'district_or_neighborhood',
            'street_address',
            'building_name',
            'postal_code',
            'landmark',
            'directions',
        ];

        $normalized = [];

        foreach ($fields as $field) {
            if (! $this->exists($field)) {
                continue;
            }

            $value = $this->input($field);

            if (! is_string($value)) {
                continue;
            }

            $value = SafeText::normalize(str_replace(["\r\n", "\r"], "\n", $value));

            $normalized[$field] = $value === ''
                ? null
                : $value;
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff_key($this->all(), $this->rules()) as $field => $value) {
                $validator->errors()->add($field, __('This field is not permitted.'));
            }
        }];
    }

    public function messages(): array
    {
        return [
            'city_or_locality.required' => __('Enter a city or locality.'),
            'address_type.required' => __('Choose a supported address type.'),
            'address_type.in' => __('Choose a supported address type.'),
            'administrative_area_id.exists' => __('Choose an active administrative area in the branch country.'),
            '*.required_without_all' => __('Enter a street address, landmark, or directions.'),
            '*.required_with' => __('Enter latitude and longitude together.'),
            '*.decimal' => __('Enter valid coordinates with up to six decimal places.'),
            '*.numeric' => __('Enter valid coordinates with up to six decimal places.'),
            '*.between' => __('Enter valid coordinates with up to six decimal places.'),
            '*.max' => __('The :attribute field must be at most :max characters.'),
            '*.missing' => __('This field is not permitted.'),
            '*.string' => __('Enter valid information for :attribute.'),
            '*.integer' => __('Enter valid information for :attribute.'),
            '*.min' => __('Enter valid information for :attribute.'),
            '*.boolean' => __('Enter valid information for :attribute.'),
        ];
    }

    public function attributes(): array
    {
        return [
            'address_type' => __('Address type'), 'administrative_area_id' => __('Administrative area'),
            'city_or_locality' => __('City or locality'), 'district_or_neighborhood' => __('District or neighborhood'),
            'street_address' => __('Street address'), 'building_name' => __('Building name'), 'postal_code' => __('Postal code'),
            'landmark' => __('Landmark'), 'directions' => __('Directions'), 'latitude' => __('Latitude'),
            'longitude' => __('Longitude'), 'is_primary' => __('Primary address'),
        ];
    }

    /**
     * T02.02 approved validation contract.
     *
     * Clinic and branch identity must come from
     * trusted route/service context, not request data.
     */
    public function rules(): array
    {
        return [
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
            'country_code' => ['missing'],
            'country_iso2' => ['missing'],
            'created_at' => ['missing'],
            'updated_at' => ['missing'],

            'administrative_area_id' => [
                'required',
                'integer',
                'min:1',
                Rule::exists(
                    'administrative_areas',
                    'id'
                )->where('is_active', true),
            ],

            'address_type' => [
                'required',
                'string',
                Rule::in([
                    'operating',
                    'entrance',
                    'delivery',
                ]),
            ],

            'city_or_locality' => [
                'required',
                'string',
                'min:1',
                'max:160',
                SafeText::rule(),
            ],

            'district_or_neighborhood' => [
                'nullable',
                'string',
                'min:1',
                'max:160',
                SafeText::rule(),
            ],

            'street_address' => [
                'required',
                'string',
                'min:1',
                SafeText::rule(),
            ],

            'building_name' => [
                'nullable',
                'string',
                'min:1',
                'max:180',
                SafeText::rule(),
            ],

            'postal_code' => [
                'nullable',
                'string',
                'min:1',
                'max:40',
                SafeText::rule(),
            ],

            'landmark' => [
                'nullable',
                'string',
                'min:1',
                'max:160',
                SafeText::rule(),
            ],

            'directions' => [
                'nullable',
                'string',
                'min:1',
                'max:2000',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && ($problem = SafeText::problem(str_replace("\n", '', $value))) !== null) {
                        $fail($problem);
                    }
                },
            ],

            'latitude' => [
                'nullable',
                'required_with:longitude',
                'numeric',
                'between:-90,90',
                'decimal:0,6',
            ],

            'longitude' => [
                'nullable',
                'required_with:latitude',
                'numeric',
                'between:-180,180',
                'decimal:0,6',
            ],

            'is_primary' => [
                'sometimes',
                'boolean',
            ],
        ];
    }
}
