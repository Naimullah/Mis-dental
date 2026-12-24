<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Finance\InventoryCategory;
use App\Models\Finance\InventoryCategoryTranslation;
use App\Models\Scopes\HidesRemoved;
use App\Models\Users\User;
use App\Policies\InventoryCategoryPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class InventoryCategories
{
    public function __construct(private readonly InventoryCategoryPolicy $policy, private readonly AuditTrail $audit) {}

    /**
     * @param  'code'|'name'|'is_active'  $sort
     * @param  'asc'|'desc'  $direction
     * @return LengthAwarePaginator<int, InventoryCategory> each with display_name and translations (table 128)
     */
    public function listing(User $actor, Clinic $clinic, string $search = '', string $status = 'all', string $sort = 'name', string $direction = 'asc'): LengthAwarePaginator
    {
        $this->policy->authorize($actor, $clinic, 'view');
        $query = InventoryCategory::query()->where('inventory_categories.clinic_id', $clinic->id);
        $display = InventoryCategoryTranslation::joinDisplayName($query, $clinic, 'inventory_categories');
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif (in_array($status, ['active', 'inactive'], true)) {
            $query->where('is_active', $status === 'active');
        }
        if ($search !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $match) => $match->whereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereExists(fn (QueryBuilder $found) => $found->from('inventory_category_translations as found')
                    ->whereColumn('found.category_id', 'inventory_categories.id')->whereNull('found.deleted_at')
                    ->whereRaw("LOWER(found.display_name) LIKE ? ESCAPE '!'", [$term])));
        }

        $query->select('inventory_categories.*')->selectRaw("$display AS display_name");
        if ($sort === 'name') {
            $query->orderByRaw("$display ".($direction === 'desc' ? 'DESC' : 'ASC'));
        } else {
            $query->orderBy("inventory_categories.$sort", $direction);
        }
        $categories = $query->orderBy('inventory_categories.id')->paginate(25)->withQueryString();

        $names = InventoryCategoryTranslation::query()->where('clinic_id', $clinic->id)
            ->whereIn('category_id', $categories->getCollection()->modelKeys())->get()->groupBy('category_id');
        $categories->getCollection()->each(fn (InventoryCategory $category) => $category->setAttribute('translations',
            (object) ($names->get($category->id)?->pluck('display_name', 'locale_code')->all() ?? [])));

        return $categories;
    }

    /** @param array<string, string|null> $translations language => name; table 128 */
    public function create(User $actor, Clinic $clinic, string $code, string $name, array $translations = []): InventoryCategory
    {
        $this->policy->authorize($actor, $clinic, 'create');
        if (InventoryCategory::withTrashed()->where('clinic_id', $clinic->id)->where('code', $code)->exists()) {
            $this->refuse($actor, $clinic, 0, 'create_refused', __('This clinic already has that inventory category code.'));
        }

        try {
            return DB::transaction(function () use ($actor, $clinic, $code, $name, $translations): InventoryCategory {
                $category = new InventoryCategory(['code' => $code, 'name' => $name]);
                $category->clinic_id = $clinic->id;
                $this->persist($category);
                $this->record($actor, $category, 'created', ['code' => [null, $code], 'name' => [null, $name], 'is_active' => [null, '1']]);
                $this->translate($actor, $category, $translations);

                return $category;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('This clinic already has that inventory category code.')]);
        }
    }

    /** @param array<string, string|null> $translations a language left out is not touched; an empty name removes it */
    public function update(User $actor, Clinic $clinic, int $id, string $code, string $name, array $translations = []): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        try {
            DB::transaction(function () use ($actor, $clinic, $id, $code, $name, $translations): void {
                $category = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
                if (InventoryCategory::withTrashed()->where('clinic_id', $clinic->id)->where('code', $code)->whereKeyNot($id)->exists()) {
                    $this->refuse($actor, $clinic, $id, 'update_refused', __('This clinic already has that inventory category code.'));
                }
                $changes = [];
                foreach (['code' => $code, 'name' => $name] as $field => $value) {
                    if ($category->{$field} !== $value) {
                        $changes[$field] = [$category->{$field}, $value];
                        $category->{$field} = $value;
                    }
                }
                if ($changes !== []) {
                    $this->persist($category);
                    $this->record($actor, $category, 'updated', $changes);
                }
                $this->translate($actor, $category, $translations);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('This clinic already has that inventory category code.')]);
        }
    }

    public function setActive(User $actor, Clinic $clinic, int $id, bool $active): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id, $active): void {
            $category = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            if ($category->is_active === $active) {
                return;
            }
            $category->is_active = $active;
            $this->persist($category);
            $this->record($actor, $category, $active ? 'activated' : 'deactivated', ['is_active' => [$active ? '0' : '1', $active ? '1' : '0']]);
        });
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $category = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            // Table 123: archive or move the items first.
            if (DB::table('inventory_items')->where('category_id', $id)->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['category' => __('This category has items, so it cannot be archived.')]);
            }
            $category->delete();
            $this->record($actor, $category, 'archived', ['deleted_at' => [null, $category->deleted_at?->toISOString()]]);
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        DB::transaction(function () use ($actor, $clinic, $id): void {
            $category = InventoryCategory::withTrashed()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            if (! $category->trashed()) {
                throw ValidationException::withMessages(['category' => __('This inventory category is not archived.')]);
            }
            if (InventoryCategory::withTrashed()->where('clinic_id', $clinic->id)->where('code', $category->code)->whereKeyNot($id)->exists()) {
                $this->refuse($actor, $clinic, $id, 'restore_refused', __('This category code is already in use in this clinic.'));
            }
            $deletedAt = $category->getRawOriginal('deleted_at');
            $category->restore();
            $this->record($actor, $category, 'restored', ['deleted_at' => [$deletedAt === null ? null : (string) $deletedAt, null]]);
        });
    }

    /**
     * Table 128, inside the caller's transaction and on a category already proved to be the clinic's.
     *
     * @param  array<string, string|null>  $translations
     */
    private function translate(User $actor, InventoryCategory $category, array $translations): void
    {
        if ($translations === []) {
            return;
        }
        $enabled = DB::table('clinic_supported_locales')->where('clinic_id', $category->clinic_id)->where('is_enabled', true)->pluck('locale_code')->all();

        foreach ($translations as $locale => $name) {
            if (! in_array($locale, $enabled, true)) {
                throw ValidationException::withMessages(["translations.$locale" => __('Choose a language enabled for this clinic.')]);
            }
            $rows = fn () => InventoryCategoryTranslation::query()->withoutGlobalScope(HidesRemoved::class)
                ->where('clinic_id', $category->clinic_id)->where('category_id', $category->id)->where('locale_code', $locale);
            $row = $rows()->lockForUpdate()->first();
            $old = $row !== null && $row->deleted_at === null ? $row->display_name : null;
            $new = $name === null || $name === '' ? null : $name;
            if ($old === $new) {
                continue;
            }

            if ($new === null) {
                $rows()->update(['deleted_at' => now()]);
            } elseif ($row !== null) {
                $rows()->update(['display_name' => $new, 'deleted_at' => null]);
            } else {
                InventoryCategoryTranslation::query()->insert(['clinic_id' => $category->clinic_id, 'category_id' => $category->id,
                    'locale_code' => $locale, 'display_name' => $new]);
            }

            $event = $new === null ? 'removed' : ($old === null ? 'created' : 'updated');
            $log = $this->audit->record('clinic.inventory_category_translation_'.$event, 'inventory_category_translation',
                $category->id.':'.$locale, $actor, clinicId: $category->clinic_id);
            $this->audit->recordChanges($log, ['display_name' => [$old, $new]]);
        }
    }

    /** @return Builder<InventoryCategory> */
    private function scoped(Clinic $clinic): Builder
    {
        return InventoryCategory::query()->where('clinic_id', $clinic->id);
    }

    private function persist(InventoryCategory $category): void
    {
        if (! $category->save()) {
            throw new RuntimeException('The inventory category write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, InventoryCategory $category, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.inventory_category_'.$event, 'inventory_category', $category->id, $actor, clinicId: $category->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }

    private function refuse(User $actor, Clinic $clinic, int $id, string $event, string $message): never
    {
        $this->audit->record('clinic.inventory_category_'.$event, 'inventory_category', $id === 0 ? null : $id, $actor, 'failure', clinicId: $clinic->id);
        throw ValidationException::withMessages(['code' => $message]);
    }
}
