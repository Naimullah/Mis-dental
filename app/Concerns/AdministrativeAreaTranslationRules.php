<?php

namespace App\Concerns;

use App\Support\SafeText;
use Closure;

trait AdministrativeAreaTranslationRules
{
    /** @param array<array-key, mixed> $rows
     * @return array<array-key, mixed>
     */
    protected function normalizeNames(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (is_array($row) && is_string($row['display_name'] ?? null)) {
                $rows[$index]['display_name'] = SafeText::normalize($row['display_name']);
            }
        }

        return $rows;
    }

    /** @return array<string, list<string|Closure>> */
    protected function translationRules(): array
    {
        return [
            'translations' => ['required', 'array', 'list'],
            'translations.*' => ['required', 'array:locale_code,action,display_name,expected_name'],
            'translations.*.locale_code' => ['bail', 'required', 'string', 'max:20',
                'regex:/\A[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*\z/', 'distinct:ignore_case'],
            'translations.*.action' => ['required', 'string', 'in:create,update,remove,restore'],
            'translations.*.display_name' => [
                'bail', 'required_if:translations.*.action,create,update',
                'missing_if:translations.*.action,remove,restore', 'string', 'max:180', SafeText::rule(),
                'regex:/[^\p{Z}\p{C}\s]/u',
            ],
            'translations.*.expected_name' => ['required_unless:translations.*.action,create',
                'missing_if:translations.*.action,create', 'string', 'max:180'],
        ];
    }

    /** @return array<string, string> */
    protected function translationMessages(): array
    {
        return [
            'translations.*.locale_code.distinct' => __('Choose each language only once.'),
            'translations.*.display_name.required_if' => __('Provide a display name or choose Remove.'),
            'translations.*.display_name.regex' => __('Provide a visible display name.'),
            'translations.*.expected_name.required_unless' => __('This translation changed. Reload the area before saving.'),
        ];
    }
}
