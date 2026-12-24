<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use InvalidArgumentException;

// Resolves allowlisted clinic copy: approved clinic override, then system text in the language, then English.
class ClinicUiText
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    /** @param array<string, string|int> $replace */
    public function get(Clinic $clinic, string $key, array $replace = [], ?string $locale = null): string
    {
        $source = config('clinic_ui_translations')[$key]
            ?? throw new InvalidArgumentException("Unsupported clinic translation key [{$key}].");
        $locale ??= app()->getLocale();

        // An override stops applying while its language is disabled for the clinic or the platform.
        $actor = auth()->user();
        $member = $actor instanceof User && $actor->scope === 'clinic' && $clinic->status === ClinicStatus::Active
            && $clinic->branches()->where('status', BranchStatus::Active->value)->get()
                ->contains(fn (ClinicBranch $branch): bool => $this->access->allows($actor, $branch));

        $override = $member ? $clinic->uiTranslationOverrides()
            ->where(['locale_code' => $locale, 'translation_key' => $key, 'review_status' => 'approved'])
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('clinic_supported_locales as membership')
                ->join('locales', 'locales.code', '=', 'membership.locale_code')
                ->whereColumn('membership.clinic_id', 'clinic_ui_translation_overrides.clinic_id')
                ->whereColumn('membership.locale_code', 'clinic_ui_translation_overrides.locale_code')
                ->where('membership.is_enabled', true)->where('locales.is_active', true))
            ->value('message_text') : null;

        // The translator returns the English source itself when the language has no line for it.
        $message = $override ?? trans()->get($source, [], $locale);

        $pairs = [];
        foreach ($replace as $name => $value) {
            $pairs[':'.$name] = (string) $value;
        }

        return strtr($message, $pairs);
    }
}
