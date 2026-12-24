<?php

namespace App\Http\Requests;

use App\Concerns\IdentityDocumentTypeTranslationRules;
use App\Concerns\IdentityDocumentTypeValidationRules;
use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Policies\IdentityDocumentTypePolicy;
use App\Policies\IdentityDocumentTypeTranslationPolicy;
use Illuminate\Foundation\Http\FormRequest;

class IdentityDocumentTypeRequest extends FormRequest
{
    use IdentityDocumentTypeTranslationRules;
    use IdentityDocumentTypeValidationRules;

    public function authorize(): bool
    {
        $policy = app(IdentityDocumentTypePolicy::class);

        return $this->user() !== null
            && $policy->allows($this->user(), $this->route('documentType') instanceof IdentityDocumentType ? 'update' : 'create')
            && (! $this->has('translations') || app(IdentityDocumentTypeTranslationPolicy::class)->canSubmit($this->user(), $this->input('translations')));
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->normalizeDocumentTypeInput($this->only(['name', 'code', 'optional_format_regex'])));
        if (is_array($this->input('translations'))) {
            $this->merge(['translations' => $this->normalizeTranslations($this->input('translations'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = ! $this->route('documentType') instanceof IdentityDocumentType;

        return $this->documentTypeRules($creating, $this->input('country_code'))
            + ($this->has('translations') ? $this->translationRules() : []);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->documentTypeMessages() + $this->translationMessages();
    }
}
