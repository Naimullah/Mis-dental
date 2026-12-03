<?php

namespace App\Http\Requests\Settings;

use App\Concerns\AccountFieldMessages;
use App\Concerns\ProfileValidationRules;
use App\Support\SafeText;
use DateTimeZone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    use AccountFieldMessages;
    use ProfileValidationRules;

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => SafeText::normalize($this->input('name'))]);
        }

        if (config('fortify.lowercase_usernames') && is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower($this->input('email'))]);
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->accountMessages();
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return $this->accountAttributes();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->profileRules($this->user()->id) + [
            'preferred_calendar_code' => ['sometimes', 'nullable', 'string', 'max:32', Rule::in(config('locale_options.calendars'))],
            'preferred_numbering_system_code' => ['sometimes', 'nullable', 'string', 'max:32', Rule::in(config('locale_options.numbering_systems'))],
            'preferred_time_zone' => ['sometimes', 'nullable', 'string', 'max:64', Rule::in(DateTimeZone::listIdentifiers())],
        ];
    }
}
