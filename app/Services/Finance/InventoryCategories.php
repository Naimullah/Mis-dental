<?php

namespace App\Services\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Finance\InventoryCategory;
use App\Models\Users\User;
use App\Policies\InventoryCategoryPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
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
     * @return LengthAwarePaginator<int, InventoryCategory>
     */
    public function listing(User $actor, Clinic $clinic, string $search = '', string $status = 'all', string $sort = 'name', string $direction = 'asc'): LengthAwarePaginator
    {
        $this->policy->authorize($actor, $clinic, 'view');
        $query = $this->scoped($clinic);
        if ($status === 'archived') {
            $query->onlyTrashed();
        } elseif (in_array($status, ['active', 'inactive'], true)) {
            $query->where('is_active', $status === 'active');
        }
        if ($search !== '') {
            $term = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $match) => $match->whereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$term]));
        }

        return $query->orderBy($sort, $direction)->orderBy('id')->paginate(25)->withQueryString();
    }

    public function create(User $actor, Clinic $clinic, string $code, string $name): InventoryCategory
    {
        $this->policy->authorize($actor, $clinic, 'create');
        if (InventoryCategory::withTrashed()->where('clinic_id', $clinic->id)->where('code', $code)->exists()) {
            $this->refuse($actor, $clinic, 0, 'create_refused', __('This clinic already has that inventory category code.'));
        }

        try {
            return DB::transaction(function () use ($actor, $clinic, $code, $name): InventoryCategory {
                $category = new InventoryCategory(['code' => $code, 'name' => $name]);
                $category->clinic_id = $clinic->id;
                $this->persist($category);
                $this->record($actor, $category, 'created', ['code' => [null, $code], 'name' => [null, $name], 'is_active' => [null, '1']]);

                return $category;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('This clinic already has that inventory category code.')]);
        }
    }

    public function update(User $actor, Clinic $clinic, int $id, string $code, string $name): void
    {
        $this->policy->authorize($actor, $clinic, 'update');
        try {
            DB::transaction(function () use ($actor, $clinic, $id, $code, $name): void {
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
                if ($changes === []) {
                    return;
                }
                $this->persist($category);
                $this->record($actor, $category, 'updated', $changes);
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
