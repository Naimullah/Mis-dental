<?php

namespace App\Concerns;

use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Support\SafeText;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

trait AdministrativeAreaValidationRules
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function normalizeAreaInput(array $input): array
    {
        if (is_string($input['canonical_name'] ?? null)) {
            $input['canonical_name'] = SafeText::normalize($input['canonical_name']);
        }

        if (is_string($input['level_code'] ?? null)) {
            $input['level_code'] = Str::trim($input['level_code']);
        }

        if (is_string($input['area_code'] ?? null)) {
            $code = strtoupper(Str::trim($input['area_code']));
            $input['area_code'] = $code === '' ? null : $code;
        }

        if (($input['parent_id'] ?? null) === '') {
            $input['parent_id'] = null;
        }

        return $input;
    }

    /**
     * Hierarchy rules (same country, no cycles, depth, activation) are checked by the
     * service under a country lock; these are the field rules.
     *
     * @return array<string, list<string|Exists|Closure>>
     */
    protected function areaRules(bool $creating, mixed $countryCode, ?int $areaId = null): array
    {
        $areaCode = ['bail', 'nullable', 'string', 'max:50', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/'];

        if (is_string($countryCode) && preg_match('/\A[A-Z]{2}\z/', $countryCode) === 1) {
            $areaCode[] = function (string $attribute, string $value, Closure $fail) use ($countryCode, $areaId): void {
                // Older rows can contain lowercase codes. Archive does not free a code.
                $existing = AdministrativeArea::withTrashed()->where('country_code', $countryCode)
                    ->whereRaw('upper(area_code) = ?', [strtoupper($value)])->first(['id']);
                if ($existing !== null && $existing->id !== $areaId) {
                    $fail(__('This area code is already in use.'));
                } elseif ($existing === null && $countryCode === 'AF' && in_array(strtoupper($value), AdministrativeArea::PROTECTED_AF_CODES, true)) {
                    $fail(__('This province code is protected.'));
                }
            };
        }

        return [
            'country_code' => $creating
                ? ['bail', 'required', 'string', 'regex:/\A[A-Z]{2}\z/', Rule::exists('countries', 'iso2')]
                : ['missing'],
            'deleted_at' => ['missing'],
            'parent_id' => ['nullable', 'integer', 'min:1'],
            'level_code' => ['required', 'string', 'max:40', 'regex:/\A[a-z][a-z0-9_-]*\z/'],
            'area_code' => $areaCode,
            'canonical_name' => ['required', 'string', 'max:160', SafeText::rule()],
            // Status changes after creation go through activate/deactivate.
            'is_active' => $creating ? ['sometimes', 'required', 'boolean'] : ['missing'],
        ];
    }

    /** @return array<string, string> */
    protected function areaMessages(): array
    {
        return [
            'level_code.regex' => __('Use a lowercase level code such as province, district or state.'),
            'area_code.regex' => __('Use letters, digits, dots, hyphens or underscores for the area code.'),
        ];
    }
}
