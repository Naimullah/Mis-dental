<?php

namespace App\Services\Specialties;

use App\Models\Permissions\Permission;
use App\Models\Specialties\Specialty;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SpecialtyTranslations
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function save(User $actor, int $specialtyId, array $translations): void
    {
        Gate::forUser($actor)->authorize(Permission::UPDATE_SPECIALTIES);
        DB::transaction(function () use ($actor, $specialtyId, $translations): void {
            $specialty = Specialty::query()->lockForUpdate()->findOrFail($specialtyId);
            foreach ($translations as $locale => $input) {
                $locale = DB::table('locales')->where('code', $locale)->where('is_active', true)->value('code');
                abort_if($locale === null, 422, __('Choose an active language.'));
                $before = DB::table('specialty_translations')->where(['specialty_id' => $specialtyId, 'locale_code' => $locale])->first();
                $values = ['display_name' => trim($input['display_name']), 'description' => $input['description'] ?? null];
                DB::table('specialty_translations')->updateOrInsert(['specialty_id' => $specialtyId, 'locale_code' => $locale], $values);
                $this->audit->record('specialty.translation_saved', 'specialty_translation', $specialtyId.':'.$locale, $actor,
                    after: $values, before: $before ? (array) $before : [],);
            }
        });
    }

    public function name(Specialty $specialty, string $locale): string
    {
        return DB::table('specialty_translations')->where('specialty_id', $specialty->id)->where('locale_code', $locale)
            ->value('display_name') ?? $specialty->name;
    }
}
