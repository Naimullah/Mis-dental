<?php

namespace App\Services\AdministrativeAreas;

use App\Concerns\AdministrativeAreaTranslationRules;
use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Policies\AdministrativeAreaTranslationPolicy;
use App\Services\Audit\MasterDataAudit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AdministrativeAreaTranslationService
{
    use AdministrativeAreaTranslationRules;

    /** @param array<array-key, mixed> $translations Only changed languages, one explicit action per language. */
    public function sync(AdministrativeArea $area, array $translations): void
    {
        $abilities = app(AdministrativeAreaTranslationPolicy::class)->abilities(Auth::user());
        abort_unless($abilities['create'] || $abilities['update'], 403);

        $rows = Validator::make(['translations' => $this->normalizeNames($translations)],
            $this->translationRules(), $this->translationMessages())->validate()['translations'];
        foreach ($rows as $row) {
            abort_unless($abilities[$row['action'] === 'create' ? 'create' : 'update'], 403);
        }

        DB::transaction(function () use ($area, $rows): void {
            // Lock the parent even for a missing translation. A concurrent archive must not accept a new name.
            AdministrativeArea::query()->lockForUpdate()->findOrFail($area->id);
            $enabled = DB::table('locales')->whereIn('code', array_column($rows, 'locale_code'))
                ->where('is_active', true)->orderBy('code')->lockForUpdate()->pluck('code')->all();

            foreach ($rows as $index => $row) {
                $code = $row['locale_code'];
                $action = $row['action'];
                $field = "translations.$index";
                if (! in_array($code, $enabled, true)) {
                    throw ValidationException::withMessages([$field.'.locale_code' => __('Only enabled languages can have translations.')]);
                }

                $key = ['area_id' => $area->id, 'locale_code' => $code];
                $query = DB::table('administrative_area_translations')->where($key);
                $current = (clone $query)->lockForUpdate()->first();
                if ($action === 'create' && $current !== null) {
                    throw ValidationException::withMessages([$field.'.locale_code' => __('This language already has a current or removed name.')]);
                }
                if ($action !== 'create' && ($current === null || $row['expected_name'] !== $current->display_name
                    || ($action === 'restore') !== ($current->deleted_at !== null))) {
                    throw ValidationException::withMessages([$field.'.expected_name' => __('This translation changed. Reload the area before saving.')]);
                }

                $name = $row['display_name'] ?? null;
                if ($action === 'update' && $name === $current->display_name) {
                    continue;
                }

                if ($action === 'create') {
                    DB::table('administrative_area_translations')->insert($key + ['display_name' => $name]);
                } elseif ($action === 'update') {
                    $query->update(['display_name' => $name]);
                } else {
                    $query->update(['deleted_at' => $action === 'remove' ? now()->utc() : null]);
                }

                $event = match ($action) {
                    'create' => 'created', 'update' => 'updated', 'remove' => 'removed', 'restore' => 'restored',
                    default => throw new \LogicException('Unknown translation action.'),
                };
                $before = $action === 'restore' ? null : $current?->display_name;
                $after = $action === 'restore' ? $current->display_name : $name;
                app(MasterDataAudit::class)->record('administrative_area_translation', $event, "{$area->id}:{$code}",
                    ['display_name' => [$before, $after]]);
            }
        }, 3);
        $area->unsetRelation('translations')->unsetRelation('removedTranslations');
    }
}
