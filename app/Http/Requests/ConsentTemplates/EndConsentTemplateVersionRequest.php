<?php

namespace App\Http\Requests\ConsentTemplates;

use App\Models\ConsentTemplates\ConsentTemplateVersion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** The end date is the only input of the end action. */
final class EndConsentTemplateVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', [ConsentTemplateVersion::class, (int) $this->route('clinic')]) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['effective_to' => ['bail', 'required', 'date_format:Y-m-d']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['effective_to.*' => __('Enter a valid date.')];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $input = $validator->getData();
                if (array_diff_key($input, $this->rules(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected consent version fields were submitted.'));
                }
                $date = $input['effective_to'] ?? null;
                if (is_string($date) && ! $validator->errors()->has('effective_to')
                    && ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                    $validator->errors()->add('effective_to', __('Enter a valid date.'));
                }
            },
        ];
    }
}
