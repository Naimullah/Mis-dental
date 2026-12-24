<?php

namespace App\Http\Requests;

use App\Concerns\IdentityDocumentTypeTranslationRules;
use App\Policies\IdentityDocumentTypeTranslationPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class IdentityDocumentTypeTranslationRequest extends FormRequest
{
    use IdentityDocumentTypeTranslationRules;

    public function authorize(): bool
    {
        return app(IdentityDocumentTypeTranslationPolicy::class)->canSubmit($this->user(), $this->input('translations'));
    }

    protected function prepareForValidation(): void
    {
        $rows = $this->input('translations');
        if (is_array($rows)) {
            $this->merge(['translations' => $this->normalizeTranslations($rows)]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->translationRules();
    }

    public function messages(): array
    {
        return $this->translationMessages();
    }
}
