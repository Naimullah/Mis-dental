<?php

namespace App\Services\Laboratory;

use App\Models\Clinics\Clinic;
use App\Models\Laboratory\LaboratoryService;
use App\Models\Laboratory\LaboratoryServiceTranslation;
use App\Models\Scopes\HidesRemoved;
use App\Models\Users\User;
use App\Policies\LaboratoryServiceTranslationPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LaboratoryServiceTranslations
{
    public function __construct(private readonly LaboratoryServiceTranslationPolicy $policy, private readonly AuditTrail $audit) {}

    public static function languages(int $clinicId): Builder
    {
        return DB::table('clinic_supported_locales as supported')
            ->join('locales', 'locales.code', '=', 'supported.locale_code')
            ->where('supported.clinic_id', $clinicId)->where('supported.is_enabled', true)->where('locales.is_active', true);
    }

    /**
     * LaboratoryServices holds the parent row lock and transaction. Omitted languages stay unchanged.
     *
     * @param  list<array{locale_code:string,display_name:?string,description?:?string,state?:string}>  $rows
     */
    public function apply(User $actor, Clinic $clinic, LaboratoryService $service, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $this->policy->authorize($actor, $clinic, 'view');
        abort_unless($service->clinic_id === $clinic->id && ! $service->trashed(), 404);
        $enabled = self::languages($clinic->id)->sharedLock()->pluck('locales.code')->all();
        foreach ($rows as $i => $row) {
            $locale = $row['locale_code'];
            if (! in_array($locale, $enabled, true)) {
                throw ValidationException::withMessages(["translations.$i.locale_code" => __('Choose a language enabled for this clinic.')]);
            }
            $key = ['clinic_id' => $clinic->id, 'lab_service_id' => $service->id, 'locale_code' => $locale];
            $query = LaboratoryServiceTranslation::query()->withoutGlobalScope(HidesRemoved::class)->where($key);
            $existing = (clone $query)->lockForUpdate()->first();
            $state = $existing === null ? 'new' : ($existing->deleted_at === null ? 'active' : 'archived');
            $name = $row['display_name'];
            $description = $row['description'] ?? null;
            if (isset($row['state']) && $row['state'] !== $state) {
                throw ValidationException::withMessages(["translations.$i.display_name" => __('This translation changed. Reload the service and try again.')]);
            }
            $beforeName = $state === 'active' ? $existing->display_name : null;
            $beforeDescription = $state === 'active' ? $existing->description : null;
            if ($beforeName === $name && $beforeDescription === $description) {
                continue;
            }

            $this->policy->authorize($actor, $clinic, $state === 'new' ? 'create' : 'update');
            $values = ['display_name' => $name, 'description' => $description];
            if ($state === 'new') {
                $query->insert([...$key, ...$values]);
                $event = 'created';
            } elseif ($name === null) {
                $query->update(['deleted_at' => now()]);
                $event = 'archived';
            } else {
                $query->update([...$values, 'deleted_at' => null]);
                $event = $state === 'archived' ? 'restored' : 'updated';
            }
            $log = $this->audit->record('clinic.laboratory_service_translation_'.$event, 'laboratory_service_translation',
                $service->id.':'.$locale, $actor, clinicId: $clinic->id);
            $this->audit->recordChanges($log, [
                'display_name' => [$beforeName, $name],
                'description' => [$beforeDescription, $description],
            ]);
        }
    }
}
