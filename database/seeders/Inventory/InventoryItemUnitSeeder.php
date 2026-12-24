<?php

namespace Database\Seeders\Inventory;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryItemUnit;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Table 124 sample rows for each active demo clinic that has the item (run the unit and item seeders first).
 * Local and testing only; an item that already has the unit is left as it is and each insert is audited.
 */
class InventoryItemUnitSeeder extends Seeder
{
    /** [item SKU, unit code, base units per unit]; the barcodes are left empty. */
    public const ROWS = [
        ['ANES-LIDO', 'box', '50'],
        ['MIRROR', 'box', '12'],
        ['COMP-A2', 'pcs', '4'],
        ['ALGINATE', 'g', '0.001'],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Inventory item units are seeded only in local and testing environments.');

            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (Clinic::query()->where('status', ClinicStatus::Active)->pluck('id') as $clinic) {
                foreach (self::ROWS as [$sku, $unit, $quantity]) {
                    $item = InventoryItem::query()->where('clinic_id', $clinic)->where('sku', $sku)->first();
                    if ($item === null || $item->base_unit_code === $unit
                        || ! DB::table('measurement_units')->where('code', $unit)->whereNull('deleted_at')->exists()
                        || InventoryItemUnit::withTrashed()->where('clinic_id', $clinic)->where('item_id', $item->id)->where('unit_code', $unit)->exists()) {
                        continue;
                    }
                    $row = new InventoryItemUnit(['item_id' => $item->id, 'unit_code' => $unit, 'base_units_per_unit' => $quantity]);
                    $row->clinic_id = $clinic;
                    $row->save();
                    $audit->record('clinic.inventory_item_unit_created', 'inventory_item_unit', $row->id, source: 'console', clinicId: $clinic);
                }
            }
        });
    }
}
