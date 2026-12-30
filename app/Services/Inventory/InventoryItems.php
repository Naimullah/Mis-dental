<?php

namespace App\Services\Inventory;

use App\Models\Clinics\Clinic;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryItemUnit;
use App\Models\Inventory\InventoryLot;
use App\Models\Inventory\InventoryReorderPolicy;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Users\User;
use App\Policies\InventoryItemPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Table 123 writes: create, edit, activate, deactivate, archive and restore one clinic's items. Every query is
 * limited to the clinic; each change and its audit record share a transaction.
 */
class InventoryItems
{
    public function __construct(private readonly InventoryItemPolicy $policy, private readonly AuditTrail $audit, private readonly InventoryItemTranslations $translations) {}

    /** @param array<string, mixed> $data validated by InventoryItemRequest */
    public function create(User $actor, Clinic $clinic, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'create');

        $taken = InventoryItem::withTrashed()->where('clinic_id', $clinic->id)->where('sku', $data['sku'])->value('id');
        if ($taken !== null) {
            $this->audit->record('clinic.inventory_item_write_refused', 'inventory_item', (int) $taken, $actor, 'failure', clinicId: $clinic->id);
            $this->skuTaken();
        }

        try {
            DB::transaction(function () use ($actor, $clinic, $data): void {
                $item = new InventoryItem(array_intersect_key($data, array_flip(['sku', ...InventoryItem::EDITABLE])));
                $item->clinic_id = $clinic->id;
                $this->check($clinic, $item);
                $this->persist($item);
                $changes = [];
                foreach (['sku', ...InventoryItem::EDITABLE] as $field) {
                    $changes[$field] = [null, $this->text($item->getAttribute($field))];
                }
                $this->record($actor, $item, 'created', $changes);
                $this->translations->apply($actor, $clinic, $item, $data['translations'] ?? []);
            });
        } catch (UniqueConstraintViolationException) {
            $this->skuTaken();
        }
    }

    /** @param array<string, mixed> $data validated by InventoryItemRequest */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'update');

        DB::transaction(function () use ($actor, $clinic, $id, $data): void {
            $item = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            $item->fill(array_intersect_key($data, array_flip(InventoryItem::EDITABLE)));
            if ($item->isDirty(['lot_tracking', 'expiry_tracking']) && Schema::hasTable('inventory_lots')) {
                $lots = InventoryLot::where('clinic_id', $clinic->id)->where('item_id', $id);
                if (! $item->lot_tracking && $lots->exists()) {
                    throw ValidationException::withMessages(['lot_tracking' => __('Archive the inventory lots first.')]);
                }
                if ($item->expiry_tracking && $lots->whereNull('expiry_date')->exists()) {
                    throw ValidationException::withMessages(['expiry_tracking' => __('Enter expiry dates for all current lots first.')]);
                }
            }
            if ($item->isDirty(['base_unit_code', 'lot_tracking']) && Schema::hasTable('stock_transaction_lines')
                && DB::table('stock_transaction_lines')->where('clinic_id', $clinic->id)->where('item_id', $item->id)->exists()) {
                $field = $item->isDirty('base_unit_code') ? 'base_unit_code' : 'lot_tracking';
                throw ValidationException::withMessages([$field => __('Stock movements require the original base unit and lot tracking settings.')]);
            }
            if ($item->isDirty('base_unit_code') && Schema::hasTable('treatment_material_usages')
                && DB::table('treatment_material_usages')->where('clinic_id', $clinic->id)->where('item_id', $item->id)->exists()) {
                throw ValidationException::withMessages(['base_unit_code' => __('An item used in treatment must keep its base unit.')]);
            }
            if ($item->isDirty('base_unit_code') && Schema::hasTable('purchase_order_items')
                && DB::table('purchase_order_items')->where('clinic_id', $clinic->id)->where('item_id', $item->id)->exists()) {
                throw ValidationException::withMessages(['base_unit_code' => __('An ordered item must keep its base unit.')]);
            }
            if ($item->isDirty('base_unit_code') && InventoryReorderPolicy::withTrashed()
                ->where('clinic_id', $clinic->id)->where('item_id', $item->id)->exists()) {
                throw ValidationException::withMessages(['base_unit_code' => __('An item with a reorder policy must keep its base unit.')]);
            }
            // Table 124: unit quantities are counted in the base unit, so it is settled once a row exists.
            if ($item->isDirty('base_unit_code') && InventoryItemUnit::withTrashed()
                ->where('clinic_id', $clinic->id)->where('item_id', $item->id)->exists()) {
                throw ValidationException::withMessages(['base_unit_code' => __('An item with units must keep its base unit.')]);
            }
            $changes = [];
            foreach (InventoryItem::EDITABLE as $field) {
                if ($item->isDirty($field)) {
                    $changes[$field] = [$this->text($item->getOriginal($field)), $this->text($item->getAttribute($field))];
                }
            }
            if ($changes !== []) {
                $this->check($clinic, $item);
                $this->persist($item);
                $this->record($actor, $item, 'updated', $changes);
            }
            $this->translations->apply($actor, $clinic, $item, $data['translations'] ?? []);
        });
    }

    public function setActive(User $actor, Clinic $clinic, int $id, bool $active): void
    {
        $this->policy->authorize($actor, $clinic, 'update');

        DB::transaction(function () use ($actor, $clinic, $id, $active): void {
            $item = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            if ($item->is_active === $active) {
                return;
            }
            if (! $active) {
                $this->requireNoLots($clinic, $id);
            }
            $item->is_active = $active;
            $this->persist($item);
            $this->record($actor, $item, $active ? 'activated' : 'deactivated', ['is_active' => [$this->text(! $active), $this->text($active)]]);
        });
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');

        DB::transaction(function () use ($actor, $clinic, $id): void {
            $item = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            $this->requireNoLots($clinic, $id);
            if (InventoryReorderPolicy::where('clinic_id', $clinic->id)->where('item_id', $id)->exists()) {
                throw ValidationException::withMessages(['item' => __('Archive the reorder policies first.')]);
            }
            if (! $item->delete()) {
                throw new RuntimeException('The inventory item write was cancelled.');
            }
            $this->record($actor, $item, 'archived', []);
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');

        DB::transaction(function () use ($actor, $clinic, $id): void {
            $item = InventoryItem::onlyTrashed()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            if (! InventoryCategory::query()->where('clinic_id', $clinic->id)->whereKey($item->category_id)->exists()) {
                throw ValidationException::withMessages(['item' => __('Restore the category of this item first.')]);
            }
            if (! $item->restore()) {
                throw new RuntimeException('The inventory item write was cancelled.');
            }
            $this->record($actor, $item, 'restored', []);
        });
    }

    /** A new or changed item needs this clinic's category and a unit, neither archived. */
    private function check(Clinic $clinic, InventoryItem $item): void
    {
        if ((! $item->exists || $item->isDirty('category_id'))
            && InventoryCategory::query()->where('clinic_id', $clinic->id)->where('is_active', true)->lockForUpdate()->find($item->category_id) === null) {
            throw ValidationException::withMessages(['category_id' => __('Choose an active category of this clinic.')]);
        }
        if ((! $item->exists || $item->isDirty('base_unit_code')) && MeasurementUnit::query()->lockForUpdate()->find($item->base_unit_code) === null) {
            throw ValidationException::withMessages(['base_unit_code' => __('Choose a unit that is not archived.')]);
        }
        if ($item->expiry_tracking && ! $item->lot_tracking) {
            throw ValidationException::withMessages(['expiry_tracking' => __('Expiry tracking needs lot tracking.')]);
        }
    }

    /** @return Builder<InventoryItem> */
    private function scoped(Clinic $clinic): Builder
    {
        return InventoryItem::query()->where('clinic_id', $clinic->id);
    }

    private function requireNoLots(Clinic $clinic, int $id): void
    {
        if (Schema::hasTable('inventory_lots') && InventoryLot::where('clinic_id', $clinic->id)->where('item_id', $id)->exists()) {
            throw ValidationException::withMessages(['item' => __('Archive the inventory lots first.')]);
        }
    }

    private function persist(InventoryItem $item): void
    {
        if (! $item->save()) {
            throw new RuntimeException('The inventory item write was cancelled.');
        }
    }

    private function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? '1' : '0',
            default => (string) $value,
        };
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, InventoryItem $item, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.inventory_item_'.$event, 'inventory_item', $item->id, $actor, clinicId: $item->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }

    private function skuTaken(): never
    {
        throw ValidationException::withMessages(['sku' => __('This clinic already has an item with that SKU. An archived item can be restored.')]);
    }
}
