<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ClinicTranslations
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function save(User $actor, Clinic $clinic, Locale $locale, array $data): void
    {
        DB::transaction(function () use ($actor, $clinic, $locale, $data): void {
            $clinic = $this->lockForChange($actor, $clinic);
            $locale = Locale::query()->lockForUpdate()->findOrFail($locale->code);
            if (! $locale->is_active) {
                throw ValidationException::withMessages(['locale_code' => __('Only enabled languages can have translations.')]);
            }

            $key = ['clinic_id' => $clinic->id, 'locale_code' => $locale->code];
            $values = ['display_name' => $data['display_name'], 'public_description' => $data['public_description'] ?? null];
            $previous = DB::table('clinic_translations')->where($key)->whereNull('deleted_at')->first(array_keys($values));
            if ($previous !== null && (array) $previous === $values) {
                return;
            }

            DB::table('clinic_translations')->upsert([[...$key, ...$values, 'deleted_at' => null]], array_keys($key), [...array_keys($values), 'deleted_at']);
            $this->record($previous === null ? 'created' : 'updated', $actor, $clinic, $locale);
        });
    }

    public function remove(User $actor, Clinic $clinic, Locale $locale): void
    {
        DB::transaction(function () use ($actor, $clinic, $locale): void {
            $clinic = $this->lockForChange($actor, $clinic);
            if ($clinic->translations()->where('locale_code', $locale->code)->delete() > 0) {
                $this->record('removed', $actor, $clinic, $locale);
            }
        });
    }

    private function lockForChange(User $actor, Clinic $clinic): Clinic
    {
        Gate::forUser($actor)->authorize(Permission::VIEW_CLINICS);
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_TRANSLATIONS);
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
        }

        return $clinic;
    }

    private function record(string $action, User $actor, Clinic $clinic, Locale $locale): void
    {
        $this->audit->record('clinic.translation_'.$action, 'clinic_translation', $clinic->id.':'.$locale->code, $actor, clinicId: $clinic->id);
    }
}
