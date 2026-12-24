<?php

namespace App\Services\AdministrativeAreas;

use App\Concerns\AdministrativeAreaValidationRules;
use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Models\Countries\Country;
use App\Policies\AdministrativeAreaPolicy;
use App\Services\Audit\MasterDataAudit;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * P01.05 administrative areas. Every write locks the country row, so hierarchy checks
 * (same country, no cycles, depth, activation rules) cannot race. Only unused, inactive areas can be archived.
 */
class AdministrativeAreaService
{
    use AdministrativeAreaValidationRules;

    /** @param array<string, mixed> $input */
    public function create(array $input): AdministrativeArea
    {
        return $this->write('create', function () use ($input): AdministrativeArea {
            $input = $this->normalizeAreaInput($input);
            $country = $input['country_code'] ?? null;
            $this->lockCountry($country);

            $attributes = Validator::make($input, $this->areaRules(true, $country), $this->areaMessages())->validate();
            $attributes = $this->castParent($attributes);
            $active = (bool) ($attributes['is_active'] ?? true);
            $parentId = $attributes['parent_id'] ?? null;

            $this->assertValidParent($attributes['country_code'], $parentId, null);
            $this->assertParentActive($parentId, $active, 'parent_id');

            $area = new AdministrativeArea;
            $area->country_code = $attributes['country_code'];
            $attributes['is_active'] = $active;
            unset($attributes['country_code']);

            return $this->save($area->fill($attributes));
        });
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): AdministrativeArea
    {
        return $this->write('update', function () use ($id, $input): AdministrativeArea {
            $country = AdministrativeArea::query()->whereKey($id)->value('country_code');
            $this->lockCountry($country);
            $area = AdministrativeArea::query()->lockForUpdate()->findOrFail($id);

            $input = $this->normalizeAreaInput($input);
            $attributes = Validator::make($input, $this->areaRules(false, $area->country_code, $area->id), $this->areaMessages())->validate();
            $attributes = $this->castParent($attributes);

            if ($area->protectedCode() && array_key_exists('area_code', $attributes)) {
                if ($attributes['area_code'] !== strtoupper((string) $area->area_code)) {
                    $this->fail('area_code', __('This province code is protected.'));
                }
                unset($attributes['area_code']);
            }

            if (array_key_exists('parent_id', $attributes) && $attributes['parent_id'] !== $area->parent_id) {
                $this->assertValidParent($area->country_code, $attributes['parent_id'], $area->id);
                $this->assertParentActive($attributes['parent_id'], $area->is_active, 'parent_id');
            }

            return $this->save($area->fill($attributes));
        });
    }

    public function archive(int $id): AdministrativeArea
    {
        return $this->write('archive', function () use ($id): AdministrativeArea {
            $this->lockCountry(AdministrativeArea::query()->whereKey($id)->value('country_code'));
            $area = AdministrativeArea::query()->lockForUpdate()->findOrFail($id);
            if ($area->is_active || $area->protectedCode()) {
                $this->fail('area', __('Only inactive areas without a protected code can be archived.'));
            }
            // Include retained history, even soft-deleted dependants.
            foreach ([
                'administrative_areas' => 'parent_id',
                'administrative_area_translations' => 'area_id',
                'public_holidays' => 'administrative_area_id',
                'clinic_addresses' => 'administrative_area_id',
                'branch_addresses' => 'administrative_area_id',
                'patient_addresses' => 'administrative_area_id',
            ] as $table => $column) {
                if (Schema::hasTable($table) && DB::table($table)->where($column, $id)->exists()) {
                    $this->fail('area', __('This area is still referenced and cannot be archived.'));
                }
            }

            $area->deleted_at = now()->utc();

            return $this->save($area, 'archived');
        });
    }

    public function restore(int $id): AdministrativeArea
    {
        return $this->write('restore', function () use ($id): AdministrativeArea {
            $country = AdministrativeArea::onlyTrashed()->whereKey($id)->value('country_code');
            $this->lockCountry($country);
            $area = AdministrativeArea::onlyTrashed()->lockForUpdate()->findOrFail($id);
            if (! Country::query()->whereKey($country)->where('is_active', true)->exists()) {
                $this->fail('area', __('Activate the country before restoring this area.'));
            }
            $this->assertValidParent($area->country_code, $area->parent_id, $area->id);
            if ($area->area_code !== null && AdministrativeArea::withTrashed()->where('country_code', $country)
                ->whereKeyNot($id)->whereRaw('upper(area_code) = ?', [strtoupper($area->area_code)])->exists()) {
                $this->fail('area', __('This area code is already in use.'));
            }
            $area->is_active = false;
            $area->deleted_at = null;

            return $this->save($area, 'restored');
        });
    }

    public function activate(int $id): AdministrativeArea
    {
        return $this->setActive($id, true);
    }

    public function deactivate(int $id): AdministrativeArea
    {
        return $this->setActive($id, false);
    }

    private function setActive(int $id, bool $active): AdministrativeArea
    {
        return $this->write('update', function () use ($id, $active): AdministrativeArea {
            $this->lockCountry(AdministrativeArea::query()->whereKey($id)->value('country_code'));
            $area = AdministrativeArea::query()->lockForUpdate()->findOrFail($id);

            if ($area->is_active === $active) {
                return $area;
            }

            if ($active) {
                $this->assertParentActive($area->parent_id, true, 'is_active');
            } elseif (AdministrativeArea::query()->where('parent_id', $area->id)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages([
                    'is_active' => __('Deactivate the child areas first.'),
                ]);
            }

            $area->is_active = $active;

            return $this->save($area);
        });
    }

    private function assertValidParent(string $country, ?int $parentId, ?int $selfId): void
    {
        if ($parentId === null) {
            return;
        }

        if ($selfId !== null && $parentId === $selfId) {
            $this->fail('parent_id', __('An area cannot be its own parent.'));
        }

        $parent = AdministrativeArea::query()->find($parentId);
        if ($parent === null || $parent->country_code !== $country) {
            $this->fail('parent_id', __('The parent area must be in the same country.'));
        }

        // Walk up from the new parent: meeting the area itself means a cycle.
        $depth = 1;
        $cursor = $parent;
        while ($cursor->parent_id !== null) {
            if ($cursor->parent_id === $selfId || $depth > AdministrativeArea::MAX_DEPTH) {
                $this->fail('parent_id', __('An area cannot be placed under its own descendant.'));
            }
            $cursor = AdministrativeArea::query()->findOrFail($cursor->parent_id);
            $depth++;
        }

        $height = $selfId === null ? 1 : $this->subtreeHeight($selfId);
        if ($depth + $height > AdministrativeArea::MAX_DEPTH) {
            $this->fail('parent_id', __('Areas can be nested at most :max levels deep.', ['max' => AdministrativeArea::MAX_DEPTH]));
        }
    }

    /** Levels in the subtree rooted at the area, including the area itself. */
    private function subtreeHeight(int $id): int
    {
        $height = 1;
        $ids = [$id];

        while ($height <= AdministrativeArea::MAX_DEPTH) {
            $ids = AdministrativeArea::query()->whereIn('parent_id', $ids)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            $height++;
        }

        return $height;
    }

    private function assertParentActive(?int $parentId, bool $active, string $field): void
    {
        if ($active && $parentId !== null && AdministrativeArea::query()->whereKey($parentId)->where('is_active', false)->exists()) {
            $this->fail($field, __('The parent area is inactive. Activate it first.'));
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function castParent(array $attributes): array
    {
        if (array_key_exists('parent_id', $attributes) && $attributes['parent_id'] !== null) {
            $attributes['parent_id'] = (int) $attributes['parent_id'];
        }

        return $attributes;
    }

    private function lockCountry(mixed $code): void
    {
        if (is_string($code) && $code !== '') {
            Country::query()->whereKey($code)->lockForUpdate()->first();
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /** @param Closure(): AdministrativeArea $operation */
    private function write(string $action, Closure $operation): AdministrativeArea
    {
        app(AdministrativeAreaPolicy::class)->authorize(Auth::user(), $action);

        try {
            return DB::transaction($operation, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $message = $exception->getPrevious()?->getMessage() ?? '';

            if (str_contains($message, 'areas_country_code_ci') || str_contains($message, 'administrative_areas.area_code') || str_contains($message, 'administrative_areas_country_area_code_unique')) {
                $this->fail('area_code', __('This area code is already in use.'));
            }

            throw $exception;
        }
    }

    private function save(AdministrativeArea $area, ?string $event = null): AdministrativeArea
    {
        $dirty = $area->getDirty();
        if ($dirty === []) {
            return $area;
        }
        $event ??= match (true) {
            ! $area->exists => 'created',
            array_keys($dirty) === ['is_active'] => $area->is_active ? 'activated' : 'deactivated',
            default => 'updated',
        };
        $changes = [];
        foreach ($dirty as $field => $new) {
            $old = $area->getRawOriginal($field);
            $changes[$field] = [
                $old === null ? null : (string) (is_bool($old) ? (int) $old : $old),
                $new === null ? null : (string) (is_bool($new) ? (int) $new : $new),
            ];
        }
        if (! $area->save()) {
            throw new \RuntimeException('Area write cancelled.');
        }
        app(MasterDataAudit::class)->record('administrative_area', $event, $area->id, $changes);

        return $area;
    }
}
