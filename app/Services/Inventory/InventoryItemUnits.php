<?php

namespace App\Services\Inventory;

use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryItemUnit;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Users\User;
use App\Policies\InventoryItemUnitPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Table 124 writes: create, edit, archive and restore one clinic's item units. Every query is limited to the clinic;
 * each change and its audit record share a transaction. Rows of one item and unit hold one quantity, so a new
 * quantity on one row is written to all of them, archived ones included.
 */
class InventoryItemUnits
{
    public function __construct(private readonly InventoryItemUnitPolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data validated by InventoryItemUnitRequest */
    public function create(User $actor, Clinic $clinic, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'create');

        try {
            DB::transaction(function () use ($actor, $clinic, $data): void {
                $row = new InventoryItemUnit($data);
                $row->clinic_id = $clinic->id;
                $row->base_units_per_unit = $this->quantity($data['base_units_per_unit']);
                $item = $this->parents($row);
                $this->checkBase($row, $item);
                $this->checkBarcode($row);
                $siblings = $this->siblings($row);
                if ($row->barcode === null && $siblings->contains(fn (InventoryItemUnit $other): bool => $other->barcode === null)) {
                    $this->plainTaken();
                }
                $first = $siblings->first();
                if ($first !== null && $first->base_units_per_unit !== $row->base_units_per_unit) {
                    throw ValidationException::withMessages(['base_units_per_unit' => __('Other rows of this item and unit hold :quantity. Use the same quantity.', ['quantity' => (string) BigDecimal::of($first->base_units_per_unit)->strippedOfTrailingZeros()])]);
                }
                $this->persist($row);
                $changes = [];
                foreach (['item_id', 'unit_code', ...InventoryItemUnit::EDITABLE] as $field) {
                    $changes[$field] = [null, $this->text($row->getAttribute($field))];
                }
                $this->record($actor, $row, 'created', $changes);
            });
        } catch (UniqueConstraintViolationException) {
            $this->barcodeTaken();
        }
    }

    /** @param array<string, mixed> $data validated by InventoryItemUnitRequest */
    public function update(User $actor, Clinic $clinic, int $id, array $data): void
    {
        $this->policy->authorize($actor, $clinic, 'update');

        try {
            DB::transaction(function () use ($actor, $clinic, $id, $data): void {
                $row = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
                $row->base_units_per_unit = $this->quantity($data['base_units_per_unit']);
                $row->barcode = $data['barcode'];
                $changes = [];
                foreach (InventoryItemUnit::EDITABLE as $field) {
                    if ($row->isDirty($field)) {
                        $changes[$field] = [$this->text($row->getOriginal($field)), $this->text($row->getAttribute($field))];
                    }
                }
                if ($changes === []) {
                    return;
                }
                $item = $this->parents($row);
                $this->checkBase($row, $item);
                $this->checkBarcode($row);
                $siblings = $this->siblings($row);
                if ($row->barcode === null && $siblings->contains(fn (InventoryItemUnit $other): bool => $other->barcode === null)) {
                    $this->plainTaken();
                }
                $others = isset($changes['base_units_per_unit']) ? $siblings : $siblings->take(0);
                // The database writes the new quantity to the other rows with this one.
                $this->persist($row);
                $this->record($actor, $row, 'updated', $changes);
                foreach ($others as $other) {
                    $this->record($actor, $other, 'updated', ['base_units_per_unit' => [$other->base_units_per_unit, $row->base_units_per_unit]]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            $this->barcodeTaken();
        }
    }

    public function archive(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');

        DB::transaction(function () use ($actor, $clinic, $id): void {
            $row = $this->scoped($clinic)->lockForUpdate()->findOrFail($id);
            if (! $row->delete()) {
                throw new RuntimeException('The item unit write was cancelled.');
            }
            $this->record($actor, $row, 'archived', []);
        });
    }

    public function restore(User $actor, Clinic $clinic, int $id): void
    {
        $this->policy->authorize($actor, $clinic, 'update');

        DB::transaction(function () use ($actor, $clinic, $id): void {
            $row = InventoryItemUnit::onlyTrashed()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
            $this->parents($row, 'unit');
            if (! $row->restore()) {
                throw new RuntimeException('The item unit write was cancelled.');
            }
            $this->record($actor, $row, 'restored', []);
        });
    }

    /** A new, changed or restored row needs this clinic's item and a unit, neither archived. */
    private function parents(InventoryItemUnit $row, ?string $errorKey = null): InventoryItem
    {
        $item = InventoryItem::query()->where('clinic_id', $row->clinic_id)->lockForUpdate()->find($row->item_id);
        if ($item === null) {
            throw ValidationException::withMessages([$errorKey ?? 'item_id' => __('Choose an item of this clinic that is not archived.')]);
        }
        if (MeasurementUnit::query()->lockForUpdate()->find($row->unit_code) === null) {
            throw ValidationException::withMessages([$errorKey ?? 'unit_code' => __('Choose a unit that is not archived.')]);
        }

        return $item;
    }

    private function checkBase(InventoryItemUnit $row, InventoryItem $item): void
    {
        if ($row->unit_code === $item->base_unit_code && ! BigDecimal::of($row->base_units_per_unit)->isEqualTo(1)) {
            throw ValidationException::withMessages(['base_units_per_unit' => __('The base unit of the item always holds 1.')]);
        }
    }

    /** A barcode finds one row in the clinic, so an archived row keeps it. */
    private function checkBarcode(InventoryItemUnit $row): void
    {
        if ($row->barcode !== null && InventoryItemUnit::withTrashed()->where('clinic_id', $row->clinic_id)
            ->where('barcode', $row->barcode)->when($row->exists, fn (Builder $query) => $query->whereKeyNot($row->id))->exists()) {
            $this->barcodeTaken();
        }
    }

    /**
     * The other rows of the same item and unit, archived ones included, locked.
     *
     * @return Collection<int, InventoryItemUnit>
     */
    private function siblings(InventoryItemUnit $row)
    {
        return InventoryItemUnit::withTrashed()->where('clinic_id', $row->clinic_id)->where('item_id', $row->item_id)
            ->where('unit_code', $row->unit_code)->when($row->exists, fn (Builder $query) => $query->whereKeyNot($row->id))
            ->lockForUpdate()->get();
    }

    private function quantity(mixed $value): string
    {
        return (string) BigDecimal::of((string) $value)->toScale(4);
    }

    /** @return Builder<InventoryItemUnit> */
    private function scoped(Clinic $clinic): Builder
    {
        return InventoryItemUnit::query()->where('clinic_id', $clinic->id);
    }

    private function persist(InventoryItemUnit $row): void
    {
        if (! $row->save()) {
            throw new RuntimeException('The item unit write was cancelled.');
        }
    }

    private function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, InventoryItemUnit $row, string $event, array $changes): void
    {
        $log = $this->audit->record('clinic.inventory_item_unit_'.$event, 'inventory_item_unit', $row->id, $actor, clinicId: $row->clinic_id);
        $this->audit->recordChanges($log, $changes);
    }

    private function plainTaken(): never
    {
        throw ValidationException::withMessages(['barcode' => __('This item already has this unit without a barcode. Enter a barcode, or edit or restore that row.')]);
    }

    private function barcodeTaken(): never
    {
        throw ValidationException::withMessages(['barcode' => __('This clinic already uses that barcode. An archived row can be restored.')]);
    }
}
