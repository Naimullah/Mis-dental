<?php

namespace App\Http\Requests;

use App\Concerns\AdministrativeAreaTranslationRules;
use App\Policies\AdministrativeAreaTranslationPolicy;
use Illuminate\Foundation\Http\FormRequest;

final class AdministrativeAreaTranslationRequest extends FormRequest
{
    use AdministrativeAreaTranslationRules;

    public function authorize(): bool
    {
        $abilities = app(AdministrativeAreaTranslationPolicy::class)->abilities($this->user());

        return $abilities['create'] || $abilities['update'];
    }

    protected function prepareForValidation(): void
    {
        $rows = $this->input('translations');
        if (is_array($rows)) {
            $this->merge(['translations' => $this->normalizeNames($rows)]);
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
