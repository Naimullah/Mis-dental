<?php

namespace App\Http\Requests\Patients;

use App\Enums\PatientContactRelationship;
use App\Enums\PatientContactType;
use App\Services\Patients\PatientContactValue;
use App\Support\SafeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) needs a name, relationship, type and a phone or email; update may send any subset.
 * Validates shape only; the route must supply trusted clinic, branch and patient identity.
 */
final class PatientContactRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];

        return [
            'contact_name' => [...$required, 'string', 'max:180', SafeText::rule()],
            'relationship' => [...$required, Rule::enum(PatientContactRelationship::class)],
            'contact_type' => [...$required, Rule::enum(PatientContactType::class)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40', SafeText::rule()],
            'email' => ['sometimes', 'nullable', 'string', 'max:254', SafeText::rule()],
            'is_emergency' => ['sometimes', 'boolean'],
            'is_primary' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $input = $validator->getData();
                if (array_diff_key($input, $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected patient fields were submitted.'));
                }

                $name = $input['contact_name'] ?? null;
                if (is_string($name) && ! $validator->errors()->has('contact_name') && PatientContactValue::name($name) === null) {
                    $validator->errors()->add('contact_name', __('Enter the contact\'s name.'));
                }
                $phone = $input['phone'] ?? null;
                if (is_string($phone) && trim($phone) !== '' && ! $validator->errors()->has('phone') && PatientContactValue::phone($phone) === null) {
                    $validator->errors()->add('phone', __('Enter the phone number in international format, starting with + and the country code.'));
                }
                $email = $input['email'] ?? null;
                if (is_string($email) && trim($email) !== '' && ! $validator->errors()->has('email') && PatientContactValue::email($email) === null) {
                    $validator->errors()->add('email', __('Enter a valid email address.'));
                }
                // On create a way to reach the contact is mandatory; the service re-checks the stored result on update.
                if ($this->isMethod('POST') && ! $validator->errors()->hasAny(['phone', 'email'])
                    && trim((string) ($input['phone'] ?? '')) === '' && trim((string) ($input['email'] ?? '')) === '') {
                    $validator->errors()->add('phone', __('Enter a phone number or an email address.'));
                }
            },
        ];
    }
}
