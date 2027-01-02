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

    /** @param array{display_name: string, public_description?: string|null} $data */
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
            $previous = DB::table('clinic_translations')->where($key)->lockForUpdate()->first(['display_name', 'public_description', 'deleted_at']);
            $restoring = $previous?->deleted_at !== null;
            $before = $previous === null ? null : array_intersect_key((array) $previous, $values);
            if (! $restoring && $before === $values) {
                return;
            }

            DB::table('clinic_translations')->upsert([[...$key, ...$values, 'deleted_at' => null]], array_keys($key), [...array_keys($values), 'deleted_at']);
            $this->record(
                $previous === null ? 'created' : ($restoring ? 'restored' : 'updated'), $actor, $clinic, $locale,
                $this->changes($before, $values) + ($restoring ? ['deleted_at' => [$previous->deleted_at, null]] : []),
            );
        });
    }

    public function remove(User $actor, Clinic $clinic, Locale $locale): void
    {
        DB::transaction(function () use ($actor, $clinic, $locale): void {
            $clinic = $this->lockForChange($actor, $clinic);
            $previous = DB::table('clinic_translations')->where(['clinic_id' => $clinic->id, 'locale_code' => $locale->code])
                ->whereNull('deleted_at')->first(['display_name', 'public_description']);
            if ($clinic->translations()->where('locale_code', $locale->code)->delete() > 0) {
                $this->record('removed', $actor, $clinic, $locale, $this->changes($previous === null ? null : (array) $previous, null));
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

    /**
     * Name and description before and after. These are public texts, so the values are kept; a removed
     * language shows its last texts and no new ones.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @return array<string, array{0: string|null, 1: string|null}>
     */
    private function changes(?array $old, ?array $new): array
    {
        $changes = [];
        foreach (['display_name', 'public_description'] as $field) {
            $changes[$field] = [$old[$field] ?? null, $new[$field] ?? null];
        }

        return $changes;
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(string $action, User $actor, Clinic $clinic, Locale $locale, array $changes): void
    {
        $id = $this->audit->record('clinic.translation_'.$action, 'clinic_translation', $clinic->id.':'.$locale->code, $actor, clinicId: $clinic->id);
        $this->audit->recordChanges($id, $changes);
    }
}
