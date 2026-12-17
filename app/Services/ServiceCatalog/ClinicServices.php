<?php

namespace App\Services\ServiceCatalog;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\ClinicServices\ClinicService;
use App\Models\Permissions\Permission;
use App\Models\Services\Service;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Table 45: list, add, change, deactivate and reactivate a clinic's services. The clinic row is locked for writes. */
class ClinicServices
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(['active', 'inactive'])],
            'sort' => ['sometimes', Rule::in(['code', 'display_name'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'state' => null, 'sort' => 'display_name', 'direction' => 'asc'];
    }

    /** One clinic's services, or every clinic's (with the clinic name, also searched) when none is given. */
    public function paginate(?Clinic $clinic, array $filters, bool $withTranslations = false): LengthAwarePaginator
    {
        $locale = app()->getLocale();
        $translated = fn (string $table, string $key, string $column) => DB::table($table.' as t')
            ->join('locales', 'locales.code', '=', 't.locale_code')
            ->whereColumn('t.'.$key, $column)
            ->whereNull('t.deleted_at')
            ->where('locales.is_active', true)
            ->whereIn('t.locale_code', [$locale, Str::before($locale, '-')])
            ->orderByRaw('CASE WHEN t.locale_code = ? THEN 0 ELSE 1 END', [$locale])
            ->limit(1)->select('t.display_name');
        $query = ClinicService::query()
            ->join('clinics', 'clinics.id', '=', 'clinic_services.clinic_id')
            ->leftJoin('services', 'services.id', '=', 'clinic_services.service_id')
            ->select('clinic_services.*', 'clinics.name as clinic_name', 'services.name as service_name',
                'services.default_duration_minutes as catalog_duration_minutes')
            ->selectSub($translated('clinic_service_translations', 'clinic_service_id', 'clinic_services.id'), 'localized_name')
            ->selectSub($translated('service_translations', 'service_id', 'clinic_services.service_id'), 'service_localized_name')
            ->when($clinic !== null, fn ($query) => $query->where('clinic_services.clinic_id', $clinic->id));
        if (filled($filters['q'])) {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($match) use ($clinic, $term): void {
                $match->whereRaw("LOWER(clinic_services.code) LIKE LOWER(?) ESCAPE '!'", [$term])
                    ->orWhereRaw("LOWER(clinic_services.display_name) LIKE LOWER(?) ESCAPE '!'", [$term])
                    ->orWhereExists(fn ($names) => $names->selectRaw('1')->from('clinic_service_translations as st')
                        ->join('locales as sl', 'sl.code', '=', 'st.locale_code')->where('sl.is_active', true)
                        ->whereColumn('st.clinic_service_id', 'clinic_services.id')
                        ->whereNull('st.deleted_at')
                        ->whereRaw("LOWER(st.display_name) LIKE LOWER(?) ESCAPE '!'", [$term]));
                if ($clinic === null) {
                    $match->orWhereRaw("LOWER(clinics.name) LIKE LOWER(?) ESCAPE '!'", [$term]);
                }
            });
        }
        if ($withTranslations) {
            $query->with('translations:clinic_service_id,locale_code,display_name,description');
        }
        if ($filters['state'] !== null) {
            $query->where('clinic_services.is_active', $filters['state'] === 'active');
        }

        return $query->orderBy('clinic_services.'.$filters['sort'], $filters['direction'])
            ->orderBy('clinic_services.id', $filters['direction'])
            ->paginate(20)->withQueryString();
    }

    public function create(User $actor, Clinic $clinic, string $code, ?int $serviceId, string $name, ?int $minutes): ClinicService
    {
        return $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $code, $serviceId, $name, $minutes): ClinicService {
            $this->ensureCodeFree($clinic, $code);
            $this->ensureActiveService($serviceId);
            $row = new ClinicService(['service_id' => $serviceId, 'display_name' => $name, 'default_duration_minutes' => $minutes]);
            $row->clinic_id = $clinic->id;
            $row->code = $code;
            $this->persist($actor, $row, 'created');

            return $row;
        });
    }

    public function update(User $actor, Clinic $clinic, int $id, ?int $serviceId, string $name, ?int $minutes): void
    {
        $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $id, $serviceId, $name, $minutes): void {
            $row = $this->locked($clinic, $id);
            // A link to a service deactivated later stays; only a new choice must be active.
            if ($row->service_id !== $serviceId) {
                $this->ensureActiveService($serviceId);
            }
            $row->fill(['service_id' => $serviceId, 'display_name' => $name, 'default_duration_minutes' => $minutes]);
            if ($row->isDirty()) {
                $this->persist($actor, $row, 'updated');
            }
        });
    }

    public function setActive(User $actor, Clinic $clinic, int $id, bool $active): void
    {
        $this->write($actor, $clinic, function (Clinic $clinic) use ($actor, $id, $active): void {
            $row = $this->locked($clinic, $id);
            if ($row->is_active !== $active) {
                $row->is_active = $active;
                $this->persist($actor, $row, $active ? 'reactivated' : 'deactivated');
            }
        });
    }

    private function write(User $actor, Clinic $clinic, callable $operation): mixed
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_SERVICES);

        return DB::transaction(function () use ($clinic, $operation): mixed {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['display_name' => __('A closed clinic cannot be changed.')]);
            }

            return $operation($clinic);
        });
    }

    private function locked(Clinic $clinic, int $id): ClinicService
    {
        return ClinicService::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
    }

    private function ensureActiveService(?int $serviceId): void
    {
        if ($serviceId !== null && ! Service::query()->lockForUpdate()->find($serviceId)?->is_active) {
            throw ValidationException::withMessages(['service_id' => __('Choose an active catalog service.')]);
        }
    }

    /** Compared in PHP so that letter case is ignored in every alphabet, not only ASCII. */
    private function ensureCodeFree(Clinic $clinic, string $code): void
    {
        $wanted = mb_convert_case($code, MB_CASE_FOLD);
        $taken = ClinicService::query()->where('clinic_id', $clinic->id)->pluck('code')
            ->contains(fn (string $other): bool => mb_convert_case($other, MB_CASE_FOLD) === $wanted);
        if ($taken) {
            throw ValidationException::withMessages(['code' => __('This clinic already has a service with that code.')]);
        }
    }

    private function persist(User $actor, ClinicService $row, string $event): void
    {
        $changes = [];
        foreach (array_keys($row->getDirty()) as $field) {
            $old = $row->exists ? $row->getRawOriginal($field) : null;
            $new = $row->getAttributes()[$field];
            $changes[$field] = [$old === null ? null : (string) $old, $new === null ? null : (string) (is_bool($new) ? (int) $new : $new)];
        }

        if (! $row->save()) {
            throw new RuntimeException('The clinic service write was cancelled.');
        }

        $logId = $this->audit->record('clinic.service_'.$event, 'clinic_service', $row->id, $actor, clinicId: $row->clinic_id);
        $this->audit->recordChanges($logId, $changes);
    }
}
