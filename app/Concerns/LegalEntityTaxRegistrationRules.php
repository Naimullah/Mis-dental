<?php

namespace App\Concerns;

use App\Support\SafeText;
use Illuminate\Support\Str;

trait LegalEntityTaxRegistrationRules
{
    protected function normalizeRegistration(#[\SensitiveParameter] array $data): array
    {
        if (is_string($data['tax_type'] ?? null)) {
            $data['tax_type'] = Str::lower(Str::trim($data['tax_type']));
        }

        return $data;
    }

    protected function registrationRules(): array
    {
        return [
            'id' => ['missing'],
            'created_at' => ['missing'],
            'tax_type' => ['required', 'string', 'max:40', 'regex:/\A[a-z][a-z0-9_]*\z/'],
            'tax_number' => ['bail', 'required', 'string', 'max:255', SafeText::rule()],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'clinic_id' => ['missing'],
            'legal_entity_id' => ['missing'],
            'tax_number_encrypted' => ['missing'],
        ];
    }
}
