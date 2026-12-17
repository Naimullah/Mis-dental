<?php

namespace App\Services\Clinics;

use App\Models\Clinics\Clinic;
use InvalidArgumentException;

// Resolves allowlisted clinic copy: approved clinic override, then system text in the language, then English.
class ClinicUiText
{
    /** @param array<string, string|int> $replace */
    public function get(Clinic $clinic, string $key, array $replace = [], ?string $locale = null): string
    {
        $source = config('clinic_ui_translations')[$key]
            ?? throw new InvalidArgumentException("Unsupported clinic translation key [{$key}].");
        $locale ??= app()->getLocale();

        // An override stops applying while its language is disabled for the clinic or the platform.
        $override = $clinic->uiTranslationOverrides()
            ->where(['locale_code' => $locale, 'translation_key' => $key, 'review_status' => 'approved'])
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('clinic_supported_locales as membership')
                ->join('locales', 'locales.code', '=', 'membership.locale_code')
                ->whereColumn('membership.clinic_id', 'clinic_ui_translation_overrides.clinic_id')
                ->whereColumn('membership.locale_code', 'clinic_ui_translation_overrides.locale_code')
                ->where('membership.is_enabled', true)->where('locales.is_active', true))
            ->value('message_text');

        // The translator returns the English source itself when the language has no line for it.
        $message = $override ?? trans()->get($source, [], $locale);

        $pairs = [];
        foreach ($replace as $name => $value) {
            $pairs[':'.$name] = (string) $value;
        }

        return strtr($message, $pairs);
    }
}
