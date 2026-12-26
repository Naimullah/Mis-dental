<?php

namespace App\Services\Inventory;

use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\MeasurementUnitTranslation;
use App\Models\Scopes\HidesRemoved;
use App\Services\Audit\MasterDataAudit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Table 122 writes: create, edit, archive and restore. Each change and its audit record share a transaction.
 * Data is already validated by MeasurementUnitRequest.
 */
class MeasurementUnits
{
    public function __construct(private readonly MasterDataAudit $audit) {}

    /** @param array<string, mixed> $data validated code, name, dimension, precision and translations */
    public function create(array $data): void
    {
        // An archived code stays taken: restore it instead.
        if (MeasurementUnit::withTrashed()->whereKey($data['code'])->exists()) {
            $this->audit->refused('measurement_unit', $data['code']);
            $this->codeTaken();
        }

        try {
            DB::transaction(function () use ($data): void {
                $unit = new MeasurementUnit($data);
                $this->audit->save($unit, 'measurement_unit', changes: [
                    'name' => [null, $unit->name], 'dimension' => [null, $unit->dimension], 'precision' => [null, (string) $unit->precision],
                ]);
                $this->translate($unit->code, $data['translations'] ?? []);
            });
        } catch (UniqueConstraintViolationException) {
            $this->codeTaken();
        }
    }

    /** @param array<string, mixed> $data validated name, dimension, precision and translations */
    public function update(string $code, array $data): void
    {
        DB::transaction(function () use ($code, $data): void {
            $unit = MeasurementUnit::query()->lockForUpdate()->findOrFail($code);
            $old = [$unit->name, $unit->dimension, (string) $unit->precision];
            $unit->fill(['name' => $data['name'], 'dimension' => $data['dimension'], 'precision' => (int) $data['precision']]);
            // Table 123: items record quantities in this unit, so its kind and places are settled.
            if ($unit->isDirty(['dimension', 'precision']) && $this->inUse($code)) {
                throw ValidationException::withMessages(['dimension' => __('Items use this unit, so its dimension and decimal places cannot change.')]);
            }
            $this->audit->save($unit, 'measurement_unit', changes: [
                'name' => [$old[0], $unit->name], 'dimension' => [$old[1], $unit->dimension], 'precision' => [$old[2], (string) $unit->precision],
            ]);
            $this->translate($code, $data['translations'] ?? []);
        });
    }

    /** A unit that items use cannot be archived. */
    public function setArchived(string $code, bool $archived): void
    {
        DB::transaction(function () use ($code, $archived): void {
            $unit = MeasurementUnit::withTrashed()->lockForUpdate()->findOrFail($code);
            if ($unit->trashed() === $archived) {
                return;
            }
            if ($archived && $this->inUse($code)) {
                throw ValidationException::withMessages(['archived' => __('Items use this unit, so it cannot be archived.')]);
            }
            // Table 124: a unit an item is also counted in stays available. Archived rows count.
            if ($archived && DB::table('inventory_item_units')->where('unit_code', $code)->exists()) {
                throw ValidationException::withMessages(['archived' => __('Items use this unit, so it cannot be archived.')]);
            }
            if (! ($archived ? $unit->delete() : $unit->restore())) {
                throw new RuntimeException('The measurement unit write was cancelled.');
            }
            $this->audit->record('measurement_unit', $archived ? 'archived' : 'restored', $code);
        });
    }

    /**
     * Table 129, inside the caller's transaction. A language left out is not touched; an empty name and short label
     * remove it.
     *
     * @param  array<string, array{display_name?: string|null, short_label?: string|null}>  $translations  checked by the request
     */
    private function translate(string $code, array $translations): void
    {
        foreach ($translations as $locale => $values) {
            $rows = fn () => MeasurementUnitTranslation::query()->withoutGlobalScope(HidesRemoved::class)
                ->where('unit_code', $code)->where('locale_code', $locale);
            $row = $rows()->lockForUpdate()->first();
            $old = $row !== null && $row->deleted_at === null ? [$row->display_name, $row->short_label] : [null, null];
            $new = [($values['display_name'] ?? null) ?: null, ($values['short_label'] ?? null) ?: null];
            if ($old === $new) {
                continue;
            }

            if ($new === [null, null]) {
                $rows()->update(['deleted_at' => now()]);
            } elseif ($row !== null) {
                $rows()->update(['display_name' => $new[0], 'short_label' => $new[1], 'deleted_at' => null]);
            } else {
                MeasurementUnitTranslation::query()->insert(['unit_code' => $code, 'locale_code' => $locale,
                    'display_name' => $new[0], 'short_label' => $new[1]]);
            }

            $event = $new === [null, null] ? 'removed' : ($old === [null, null] ? 'created' : 'updated');
            $this->audit->record('measurement_unit_translation', $event, $code.':'.$locale,
                ['display_name' => [$old[0], $new[0]], 'short_label' => [$old[1], $new[1]]]);
        }
    }

    private function inUse(string $code): bool
    {
        return DB::table('inventory_items')->where('base_unit_code', $code)->exists();
    }

    private function codeTaken(): never
    {
        throw ValidationException::withMessages(['code' => __('This unit code is already in use. An archived unit can be restored.')]);
    }
}
