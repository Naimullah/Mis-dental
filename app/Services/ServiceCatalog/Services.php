<?php

namespace App\Services\ServiceCatalog;

use App\Models\Permissions\Permission;
use App\Models\Services\Service;
use App\Models\Services\ServiceCategory;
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

/** Table 43: list, create, change, deactivate and reactivate services. */
class Services
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer'],
            'state' => ['nullable', Rule::in(['active', 'inactive'])],
            'sort' => ['sometimes', Rule::in(['code', 'name'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'category' => null, 'state' => null, 'sort' => 'name', 'direction' => 'asc'];
    }

    public function paginate(array $filters, bool $withTranslations = false): LengthAwarePaginator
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
        $query = Service::query()
            ->join('service_categories', 'service_categories.id', '=', 'services.category_id')
            ->select('services.*', 'service_categories.name as category_name')
            ->selectSub($translated('service_translations', 'service_id', 'services.id'), 'localized_name')
            ->selectSub($translated('service_category_translations', 'category_id', 'services.category_id'), 'category_localized_name');
        if ($withTranslations) {
            $query->with('translations:service_id,locale_code,display_name,description');
        }
        if (filled($filters['q'])) {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("LOWER(services.code) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(services.name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereExists(fn ($names) => $names->selectRaw('1')->from('service_translations as st')
                    ->join('locales as sl', 'sl.code', '=', 'st.locale_code')->where('sl.is_active', true)
                    ->whereColumn('st.service_id', 'services.id')
                    ->whereNull('st.deleted_at')
                    ->whereRaw("LOWER(st.display_name) LIKE LOWER(?) ESCAPE '!'", [$term])));
        }
        if ($filters['category'] !== null) {
            $query->where('services.category_id', $filters['category']);
        }
        if ($filters['state'] !== null) {
            $query->where('services.is_active', $filters['state'] === 'active');
        }

        return $query->orderBy('services.'.$filters['sort'], $filters['direction'])
            ->orderBy('services.id', $filters['direction'])
            ->paginate(20)->withQueryString();
    }

    public function create(User $actor, string $code, int $categoryId, string $name, ?int $minutes): Service
    {
        return $this->write($actor, function () use ($actor, $code, $categoryId, $name, $minutes): Service {
            $this->ensureCodeFree($code);
            $this->ensureActiveCategory($categoryId);
            $service = new Service(['category_id' => $categoryId, 'name' => $name, 'default_duration_minutes' => $minutes]);
            $service->code = $code;
            $this->persist($actor, $service, 'created');

            return $service;
        });
    }

    public function update(User $actor, int $id, int $categoryId, string $name, ?int $minutes): void
    {
        $this->write($actor, function () use ($actor, $id, $categoryId, $name, $minutes): void {
            $service = Service::query()->lockForUpdate()->findOrFail($id);
            // A service stays under a category that was deactivated later; only a new choice must be active.
            if ($service->category_id !== $categoryId) {
                $this->ensureActiveCategory($categoryId);
            }
            $service->fill(['category_id' => $categoryId, 'name' => $name, 'default_duration_minutes' => $minutes]);
            if ($service->isDirty()) {
                $this->persist($actor, $service, 'updated');
            }
        });
    }

    public function setActive(User $actor, int $id, bool $active): void
    {
        $this->write($actor, function () use ($actor, $id, $active): void {
            $service = Service::query()->lockForUpdate()->findOrFail($id);
            if ($service->is_active !== $active) {
                $service->is_active = $active;
                $this->persist($actor, $service, $active ? 'reactivated' : 'deactivated');
            }
        });
    }

    private function write(User $actor, callable $operation): mixed
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_SERVICES);

        return DB::transaction($operation);
    }

    private function ensureActiveCategory(int $categoryId): void
    {
        if (! ServiceCategory::query()->lockForUpdate()->find($categoryId)?->is_active) {
            throw ValidationException::withMessages(['category_id' => __('Choose an active service category.')]);
        }
    }

    /** Compared in PHP so that letter case is ignored in every alphabet, not only ASCII. */
    private function ensureCodeFree(string $code): void
    {
        $wanted = mb_convert_case($code, MB_CASE_FOLD);
        $taken = Service::query()->pluck('code')
            ->contains(fn (string $other): bool => mb_convert_case($other, MB_CASE_FOLD) === $wanted);
        if ($taken) {
            throw ValidationException::withMessages(['code' => __('A service with this code already exists.')]);
        }
    }

    private function persist(User $actor, Service $service, string $event): void
    {
        $changes = [];
        foreach (array_keys($service->getDirty()) as $field) {
            $old = $service->exists ? $service->getRawOriginal($field) : null;
            $new = $service->getAttributes()[$field];
            $changes[$field] = [$old === null ? null : (string) $old, $new === null ? null : (string) (is_bool($new) ? (int) $new : $new)];
        }

        if (! $service->save()) {
            throw new RuntimeException('The service write was cancelled.');
        }

        $logId = $this->audit->record('service.'.$event, 'service', $service->id, $actor);
        $this->audit->recordChanges($logId, $changes);
    }
}
