<?php

namespace App\Services\Tutorials;

use App\Models\Tutorials\TutorialStep;
use App\Models\Tutorials\TutorialStepTranslation;
use App\Models\Users\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * P05.02/P05.03 what one user sees on "Getting started": active steps for everyone or for one
 * of the user's roles, in order, each in the best available language (exact → base →
 * default language; a step with none of these is skipped), with the user's own progress.
 */
class TutorialGuide
{
    /**
     * @return list<array{step_code: string, title: string, description: string, locale_code: string, completed_at: string|null}>
     */
    public function stepsFor(User $user, string $locale): array
    {
        $roles = $this->roleCodes($user);
        $rows = TutorialStep::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('applies_to_role', '*')->orWhereIn('applies_to_role', $roles))
            ->orderBy('sort_order')->orderBy('step_code')
            ->with('translations')->get();

        $chain = array_values(array_unique([$locale, Str::before($locale, '-'), (string) config('app.fallback_locale', 'en')]));
        $activeLocales = DB::table('locales')->where('is_active', true)->pluck('code')->all();
        $completed = $user->scope === 'platform' && $user->is_active ? $this->completedAt($user) : [];

        $steps = [];
        foreach ($rows as $step) {
            $code = $step->step_code;
            $byLocale = $step->translations->filter(fn (TutorialStepTranslation $row): bool => in_array($row->locale_code, $activeLocales, true))->keyBy('locale_code');
            $chosen = null;
            foreach ($chain as $candidate) {
                if ($byLocale->has($candidate)) {
                    $chosen = $byLocale->get($candidate);
                    break;
                }
            }

            if ($chosen !== null) {
                $steps[] = [
                    'step_code' => (string) $code,
                    'title' => $chosen->title,
                    'description' => $chosen->description ?? '',
                    'locale_code' => $chosen->locale_code,
                    'completed_at' => $completed[$code] ?? null,
                ];
            }
        }

        return $steps;
    }

    /** Whether the user's guide shows this step in this language, so they may tick it. */
    public function offers(User $user, string $stepCode, string $locale): bool
    {
        return in_array($stepCode, array_column($this->stepsFor($user, $locale), 'step_code'), true);
    }

    /** @return list<string> */
    private function roleCodes(User $user): array
    {
        return array_values(DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $user->getKey())
            ->whereNull('roles.clinic_id')
            ->distinct()
            ->pluck('roles.code')
            ->map(fn ($code): string => (string) $code)
            ->all());
    }

    /** @return array<string, string> */
    private function completedAt(User $user): array
    {
        return DB::table('tutorial_progress')
            ->where('user_id', $user->getKey())
            ->whereNull('clinic_id')
            ->whereNull('deleted_at')->whereNotNull('completed_at')
            ->pluck('completed_at', 'step_code')
            ->map(fn ($at): string => Date::parse($at)->toIso8601String())
            ->all();
    }
}
