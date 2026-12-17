<?php

namespace App\Services\MedicalConditions;

use App\Http\Requests\MedicalConditions\MedicalConditionTranslationRequest;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\MedicalConditions\MedicalConditionTranslation;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class MedicalConditionTranslations
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @return list<array{locale_code: string, display_name: string, description: ?string}> */
    public function forCondition(User $actor, int $conditionId): array
    {
        Gate::forUser($actor)->authorize('viewAny', MedicalConditionTranslation::class);
        MedicalCondition::withTrashed()->findOrFail($conditionId);

        return DB::table('medical_condition_translations')->where('condition_id', $conditionId)
            ->whereNull('deleted_at')->orderBy('locale_code')
            ->get(['locale_code', 'display_name', 'description'])
            ->map(fn ($row): array => (array) $row)->all();
    }

    /**
     * Create or update the single label for a condition and language.
     *
     * @param  array<string, mixed>  $input
     */
    public function save(User $actor, int $conditionId, string $locale, array $input): MedicalConditionTranslation
    {
        return DB::transaction(function () use ($actor, $conditionId, $locale, $input) {
            $condition = MedicalCondition::lockForUpdate()->findOrFail($conditionId);
            $existing = DB::table('medical_condition_translations')
                ->where(['condition_id' => $conditionId, 'locale_code' => $locale])->first();
            Gate::forUser($actor)->authorize($existing === null ? 'create' : 'update', MedicalConditionTranslation::class);

            if (! DB::table('locales')->where('code', $locale)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['locale' => __('Choose an available language.')]);
            }
            // A live label is clinical wording: it can only change after the condition is withdrawn.
            if ($condition->is_active) {
                throw ValidationException::withMessages(['condition' => __('Deactivate this condition before changing its translations.')]);
            }
            $data = Validator::make(MedicalConditionTranslationRequest::normalize($input),
                MedicalConditionTranslationRequest::constraints())->validate();
            $values = ['display_name' => $data['display_name'], 'description' => $data['description'] ?? null];

            if ($existing === null) {
                DB::table('medical_condition_translations')->insert(
                    ['condition_id' => $conditionId, 'locale_code' => $locale] + $values);
            } elseif ($existing->deleted_at !== null || $existing->display_name !== $values['display_name']
                || $existing->description !== $values['description']) {
                DB::table('medical_condition_translations')
                    ->where(['condition_id' => $conditionId, 'locale_code' => $locale])
                    ->update($values + ['deleted_at' => null]);
            } else {
                return MedicalConditionTranslation::where(['condition_id' => $conditionId, 'locale_code' => $locale])->firstOrFail();
            }
            // No label text in the audit record; the entity id is the parent condition.
            $this->audit->record('medical_condition_translation.'.($existing === null ? 'created' : 'updated'),
                'medical_condition_translation', $conditionId, $actor);

            return MedicalConditionTranslation::where(['condition_id' => $conditionId, 'locale_code' => $locale])->firstOrFail();
        }, 3);
    }

    /** Label for a language, falling back to the default language, then to the condition's own name. */
    public static function label(int $conditionId, string $locale): string
    {
        $fallback = (string) config('app.fallback_locale', 'en');
        $labels = DB::table('medical_condition_translations')->where('condition_id', $conditionId)
            ->whereNull('deleted_at')->whereIn('locale_code', [$locale, $fallback])
            ->pluck('display_name', 'locale_code');

        return $labels[$locale] ?? $labels[$fallback]
            ?? (string) MedicalCondition::withTrashed()->whereKey($conditionId)->value('name');
    }
}
