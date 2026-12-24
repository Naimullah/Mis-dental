<?php

namespace App\Services\Inventory;

use App\Models\Inventory\MeasurementUnit;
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

    /** @param array<string, mixed> $data validated code, name, dimension and precision */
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
            });
        } catch (UniqueConstraintViolationException) {
            $this->codeTaken();
        }
    }

    /** @param array<string, mixed> $data validated name, dimension and precision */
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

    private function inUse(string $code): bool
    {
        return DB::table('inventory_items')->where('base_unit_code', $code)->exists();
    }

    private function codeTaken(): never
    {
        throw ValidationException::withMessages(['code' => __('This unit code is already in use. An archived unit can be restored.')]);
    }
}
