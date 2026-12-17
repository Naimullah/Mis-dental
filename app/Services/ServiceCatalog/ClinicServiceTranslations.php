<?php

namespace App\Services\ServiceCatalog;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\ClinicServices\ClinicService;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Table 46: save and remove a clinic service's display name and description in one of the clinic's languages. */
class ClinicServiceTranslations
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function save(User $actor, Clinic $clinic, int $id, string $locale, string $name, ?string $description): void
    {
        $this->write($actor, $clinic, $id, function (ClinicService $service) use ($actor, $locale, $name, $description): void {
            $enabled = DB::table('clinic_supported_locales as c')->join('locales as l', 'l.code', '=', 'c.locale_code')
                ->where(['c.clinic_id' => $service->clinic_id, 'c.locale_code' => $locale, 'c.is_enabled' => true, 'l.is_active' => true])
                ->exists();
            if (! $enabled) {
                throw ValidationException::withMessages(['locale_code' => __('Choose a language enabled for this clinic.')]);
            }

            $key = ['clinic_id' => $service->clinic_id, 'clinic_service_id' => $service->id, 'locale_code' => $locale];
            $previous = DB::table('clinic_service_translations')->where($key)->whereNull('deleted_at')->lockForUpdate()->first();
            $values = ['display_name' => $name, 'description' => $description];
            $changes = $this->changes((array) $previous, $values);
            if ($changes === []) {
                return;
            }

            DB::table('clinic_service_translations')->updateOrInsert($key, [...$values, 'deleted_at' => null]);
            $this->record($actor, $previous === null ? 'created' : 'updated', $service, $locale, $changes);
        });
    }

    public function remove(User $actor, Clinic $clinic, int $id, string $locale): void
    {
        $this->write($actor, $clinic, $id, function (ClinicService $service) use ($actor, $locale): void {
            $key = ['clinic_service_id' => $service->id, 'locale_code' => $locale];
            $previous = DB::table('clinic_service_translations')->where($key)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($previous !== null) {
                DB::table('clinic_service_translations')->where($key)->update(['deleted_at' => now()]);
                $changes = $this->changes((array) $previous, ['display_name' => null, 'description' => null]);
                $this->record($actor, 'removed', $service, $locale, $changes);
            }
        });
    }

    private function write(User $actor, Clinic $clinic, int $id, callable $operation): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_SERVICE_TRANSLATIONS);

        DB::transaction(function () use ($clinic, $id, $operation): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['locale_code' => __('A closed clinic cannot be changed.')]);
            }

            $operation(ClinicService::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id));
        });
    }

    /** @return array<string, array{0: ?string, 1: ?string}> */
    private function changes(array $previous, array $values): array
    {
        $changes = [];
        foreach ($values as $field => $new) {
            $old = $previous[$field] ?? null;
            if ($old !== $new) {
                $changes[$field] = [$old, $new];
            }
        }

        return $changes;
    }

    private function record(User $actor, string $event, ClinicService $service, string $locale, array $changes): void
    {
        $logId = $this->audit->record('clinic.service_translation_'.$event, 'clinic_service_translation', $service->id.':'.$locale,
            $actor, clinicId: $service->clinic_id);
        $this->audit->recordChanges($logId, $changes);
    }
}
