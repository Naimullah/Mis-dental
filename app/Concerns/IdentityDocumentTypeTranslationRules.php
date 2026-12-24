<?php

namespace App\Concerns;

use App\Support\SafeText;
use Closure;

trait IdentityDocumentTypeTranslationRules
{
    /** @param array<array-key, mixed> $rows
     * @return array<array-key, mixed>
     */
    protected function normalizeTranslations(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (is_array($row) && is_string($row['display_name'] ?? null)) {
                $rows[$index]['display_name'] = SafeText::normalize($row['display_name']);
            }
            if (is_array($row) && is_string($row['help_text'] ?? null)) {
                $help = SafeText::normalize(str_replace(["\r\n", "\r"], "\n", $row['help_text']));
                $rows[$index]['help_text'] = $help === '' ? null : $help;
            }
        }

        return $rows;
    }

    /** @return array<string, list<string|Closure>> */
    protected function translationRules(): array
    {
        return [
            'translations' => ['required', 'array', 'list'],
            'translations.*' => ['required', 'array:locale_code,action,display_name,help_text,expected_name,expected_help'],
            'translations.*.locale_code' => ['bail', 'required', 'string', 'max:20',
                'regex:/\A[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*\z/', 'distinct:ignore_case'],
            'translations.*.action' => ['required', 'string', 'in:create,update,remove,restore'],
            'translations.*.display_name' => [
                'bail', 'required_if:translations.*.action,create,update',
                'missing_if:translations.*.action,remove,restore', 'string', 'max:160', SafeText::rule(),
                'regex:/[^\p{Z}\p{C}\s]/u',
            ],
            'translations.*.help_text' => ['bail', 'missing_if:translations.*.action,remove,restore', 'nullable', 'string', 'max:4000',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && ($problem = SafeText::problem(str_replace("\n", '', $value))) !== null) {
                        $fail($problem);
                    }
                }],
            'translations.*.expected_help' => ['missing_if:translations.*.action,create', 'nullable', 'string', 'max:4000'],
            'translations.*.expected_name' => ['required_unless:translations.*.action,create',
                'missing_if:translations.*.action,create', 'string', 'max:160'],
        ];
    }

    /** @return array<string, string> */
    protected function translationMessages(): array
    {
        return [
            'translations.*.locale_code.distinct' => __('Choose each language only once.'),
            'translations.*.display_name.required_if' => __('Provide a display name or choose Remove.'),
            'translations.*.display_name.regex' => __('Provide a visible display name.'),
            'translations.*.expected_name.required_unless' => __('This translation changed. Reload the document type before saving.'),
        ];
    }
}
