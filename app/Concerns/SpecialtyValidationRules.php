<?php

namespace App\Concerns;

use App\Models\Specialties\Specialty;
use App\Support\SafeText;

/** Table 109: one set of rules for the request and the service. Uniqueness is checked by the service. */
trait SpecialtyValidationRules
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function normalizeSpecialtyInput(array $input): array
    {
        if (is_string($input['name'] ?? null)) {
            $input['name'] = SafeText::normalize($input['name']);
        }
        if (is_string($input['code'] ?? null)) {
            $input['code'] = strtoupper(trim($input['code']));
        }

        return $input;
    }

    /** @return array<string, array<int, mixed>> */
    protected function specialtyRules(bool $creating): array
    {
        return [
            // On an edit the code may be repeated but the service refuses a different one.
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'regex:'.Specialty::CODE_PATTERN],
            'name' => ['bail', 'required', 'string', 'max:180', SafeText::rule()],
        ];
    }
}
