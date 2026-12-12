<?php

namespace App\Http\Requests\Patients;

use App\Enums\BirthDatePrecision;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class PatientWriteRequest extends FormRequest
{
    abstract protected function registering(): bool;

    public function rules(): array
    {
        $required = $this->registering() ? ['required'] : ['sometimes', 'required'];

        return [
            'first_name' => [...$required, 'string', 'max:180', SafeText::rule()],
            'last_name' => [...$required, 'string', 'max:180', SafeText::rule()],
            'father_name' => ['sometimes', 'nullable', 'string', 'max:180', SafeText::rule()],
            'gender_code' => ['sometimes', 'nullable', 'string', 'max:40', Rule::exists('genders', 'code')->where('is_active', true)],
            'birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.now('UTC')->toDateString()],
            'birth_date_precision' => [...$required, Rule::enum(BirthDatePrecision::class)],
            'occupation' => ['sometimes', 'nullable', 'string', 'max:160', SafeText::rule()],
            'blood_group' => ['sometimes', 'nullable', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'preferred_locale_code' => ['sometimes', 'nullable', 'string', 'max:20', Rule::exists('locales', 'code')->where('is_active', true)],
        ];
    }

    public function attributes(): array
    {
        return [
            'first_name' => __('First name'),
            'last_name' => __('Last name'),
            'father_name' => __('Father name'),
            'gender_code' => __('Gender'),
            'birth_date' => __('Birth date'),
            'birth_date_precision' => __('Birth date precision'),
            'occupation' => __('Occupation'),
            'blood_group' => __('Blood group'),
            'preferred_locale_code' => __('Preferred language'),
        ];
    }

    /**
     * Validate the approved storage format only; the route must supply trusted identity.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $input = $validator->getData();
                if (array_diff_key($input, $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected patient fields were submitted.'));
                }

                $hasDate = array_key_exists('birth_date', $input);
                $hasPrecision = array_key_exists('birth_date_precision', $input);
                if (! $this->registering() && ! $hasDate && ! $hasPrecision) {
                    return;
                }
                if ($validator->errors()->has('birth_date') || $validator->errors()->has('birth_date_precision')) {
                    return;
                }
                if (! $hasPrecision || (! $this->registering() && ! $hasDate)) {
                    $validator->errors()->add('birth_date_precision', __('Submit the birth date and its precision together.'));

                    return;
                }

                $date = $input['birth_date'] ?? null;
                $valid = match (BirthDatePrecision::from($input['birth_date_precision'])) {
                    BirthDatePrecision::Unknown => $date === null,
                    BirthDatePrecision::Exact => $date !== null,
                    BirthDatePrecision::Month => $date !== null && str_ends_with($date, '-01'),
                    BirthDatePrecision::Year => $date !== null && str_ends_with($date, '-01-01'),
                };
                if (! $valid) {
                    $validator->errors()->add('birth_date', __('The birth date does not match its recorded precision.'));
                }
            },
        ];
    }
}
