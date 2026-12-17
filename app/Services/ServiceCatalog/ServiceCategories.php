<?php

namespace App\Services\ServiceCatalog;

use App\Models\Permissions\Permission;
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

/** Table 41: list, create, change, deactivate and reactivate service categories. */
class ServiceCategories
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(['active', 'inactive'])],
            'sort' => ['sometimes', Rule::in(['code', 'name'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'state' => null, 'sort' => 'name', 'direction' => 'asc'];
    }

    public function paginate(array $filters, bool $withTranslations = false): LengthAwarePaginator
    {
        $locale = app()->getLocale();
        $names = fn (string $column) => DB::table('service_category_translations as t')
            ->join('locales', 'locales.code', '=', 't.locale_code')
            ->whereColumn('t.category_id', $column)
            ->whereNull('t.deleted_at')
            ->where('locales.is_active', true)
            ->whereIn('t.locale_code', [$locale, Str::before($locale, '-')])
            ->orderByRaw('CASE WHEN t.locale_code = ? THEN 0 ELSE 1 END', [$locale])
            ->limit(1);
        $query = ServiceCategory::query()
            ->leftJoin('service_categories as parents', 'parents.id', '=', 'service_categories.parent_id')
            ->select('service_categories.*', 'parents.name as parent_name')
            ->selectSub($names('service_categories.id')->select('t.display_name'), 'localized_name')
            ->selectSub($names('parents.id')->select('t.display_name'), 'parent_localized_name');
        if ($withTranslations) {
            $query->with('translations:category_id,locale_code,display_name');
        }
        if (filled($filters['q'])) {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("LOWER(service_categories.code) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(service_categories.name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereExists(fn ($translated) => $translated->selectRaw('1')->from('service_category_translations as st')
                    ->join('locales as sl', 'sl.code', '=', 'st.locale_code')->where('sl.is_active', true)
                    ->whereColumn('st.category_id', 'service_categories.id')
                    ->whereNull('st.deleted_at')
                    ->whereRaw("LOWER(st.display_name) LIKE LOWER(?) ESCAPE '!'", [$term])));
        }
        if ($filters['state'] !== null) {
            $query->where('service_categories.is_active', $filters['state'] === 'active');
        }

        return $query->orderBy('service_categories.'.$filters['sort'], $filters['direction'])
            ->orderBy('service_categories.id', $filters['direction'])
            ->paginate(20)->withQueryString();
    }

    public function create(User $actor, string $code, string $name, ?int $parentId): ServiceCategory
    {
        return $this->write($actor, function () use ($actor, $code, $name, $parentId): ServiceCategory {
            $this->ensureCodeFree($code);
            $this->ensureParent(null, $parentId);
            $category = new ServiceCategory(['name' => $name, 'parent_id' => $parentId]);
            $category->code = $code;
            $this->persist($actor, $category, 'created');

            return $category;
        });
    }

    public function update(User $actor, int $id, string $name, ?int $parentId): void
    {
        $this->write($actor, function () use ($actor, $id, $name, $parentId): void {
            $category = ServiceCategory::query()->lockForUpdate()->findOrFail($id);
            if ($category->parent_id !== $parentId) {
                $this->ensureParent($category, $parentId);
            }
            $category->fill(['name' => $name, 'parent_id' => $parentId]);
            if ($category->isDirty()) {
                $this->persist($actor, $category, 'updated');
            }
        });
    }

    public function setActive(User $actor, int $id, bool $active): void
    {
        $this->write($actor, function () use ($actor, $id, $active): void {
            $category = ServiceCategory::query()->lockForUpdate()->findOrFail($id);
            if ($category->is_active !== $active) {
                $category->is_active = $active;
                $this->persist($actor, $category, $active ? 'reactivated' : 'deactivated');
            }
        });
    }

    private function write(User $actor, callable $operation): mixed
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_SERVICE_CATEGORIES);

        return DB::transaction($operation);
    }

    /** A new or changed parent must be active and must not create a cycle. */
    private function ensureParent(?ServiceCategory $category, ?int $parentId): void
    {
        if ($parentId === null) {
            return;
        }

        $parent = ServiceCategory::query()->lockForUpdate()->find($parentId);
        if ($parent === null || ! $parent->is_active) {
            throw ValidationException::withMessages(['parent_id' => __('Choose an active parent category.')]);
        }

        $seen = [];
        while ($category !== null && $parent !== null && ! isset($seen[$parent->id])) {
            if ($parent->id === $category->id) {
                throw ValidationException::withMessages(['parent_id' => __('A category cannot be placed under itself.')]);
            }
            $seen[$parent->id] = true;
            $parent = $parent->parent_id === null ? null : ServiceCategory::query()->find($parent->parent_id);
        }
    }

    /** Compared in PHP so that letter case is ignored in every alphabet, not only ASCII. */
    private function ensureCodeFree(string $code): void
    {
        $wanted = mb_convert_case($code, MB_CASE_FOLD);
        $taken = ServiceCategory::query()->pluck('code')
            ->contains(fn (string $other): bool => mb_convert_case($other, MB_CASE_FOLD) === $wanted);
        if ($taken) {
            throw ValidationException::withMessages(['code' => __('A service category with this code already exists.')]);
        }
    }

    private function persist(User $actor, ServiceCategory $category, string $event): void
    {
        $changes = [];
        foreach (array_keys($category->getDirty()) as $field) {
            $old = $category->exists ? $category->getRawOriginal($field) : null;
            $new = $category->getAttributes()[$field];
            $changes[$field] = [$old === null ? null : (string) $old, $new === null ? null : (string) (is_bool($new) ? (int) $new : $new)];
        }

        if (! $category->save()) {
            throw new RuntimeException('The service category write was cancelled.');
        }

        $logId = $this->audit->record('service_category.'.$event, 'service_category', $category->id, $actor);
        $this->audit->recordChanges($logId, $changes);
    }
}
