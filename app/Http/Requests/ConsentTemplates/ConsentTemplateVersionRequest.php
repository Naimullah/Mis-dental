<?php

namespace App\Http\Requests\ConsentTemplates;

use App\Models\ConsentTemplates\ConsentTemplateVersion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Publishing a version. The wording is sent as `content`; the hash and storage key are always derived by the
 * server and are never accepted. Status, tenant, creator and end-date fields are rejected.
 */
final class ConsentTemplateVersionRequest extends FormRequest
{
    public const MAX_CONTENT = 50000;

    public function authorize(): bool
    {
        return $this->user()?->can('create', [ConsentTemplateVersion::class, (int) $this->route('clinic')]) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return self::constraints();
    }

    /** @return array<string, list<mixed>> */
    public static function constraints(): array
    {
        return [
            'locale_code' => ['bail', 'required', 'string', 'max:20', Rule::exists('locales', 'code')->where('is_active', 1)],
            'version_code' => ['bail', 'required', 'string', 'max:40', 'regex:/\A[A-Z0-9][A-Z0-9_.-]*\z/'],
            'effective_from' => ['bail', 'required', 'date_format:Y-m-d'],
            'content' => ['bail', 'required', 'string', 'max:'.self::MAX_CONTENT],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('version_code'))) {
            $this->merge(['version_code' => strtoupper(trim($this->input('version_code')))]);
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'locale_code.*' => __('Select an active language.'),
            'version_code.regex' => __('Enter a valid version code.'),
            'version_code.*' => __('Enter a valid version code.'),
            'effective_from.*' => __('Enter a valid date.'),
            'content.*' => __('Enter the consent text.'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $input = $validator->getData();
                if (array_diff_key($input, self::constraints(), array_flip(['_token', '_method'])) !== []) {
                    $validator->errors()->add('request', __('Unexpected consent version fields were submitted.'));
                }
                if (is_string($input['content'] ?? null) && str_contains($input['content'], "\0")) {
                    $validator->errors()->add('content', __('Enter the consent text.'));
                }
                $date = $input['effective_from'] ?? null;
                if (is_string($date) && ! $validator->errors()->has('effective_from')
                    && ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                    $validator->errors()->add('effective_from', __('Enter a valid date.'));
                }
            },
        ];
    }
}
