<?php

namespace Database\Seeders\Inventory;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Table 123 sample items for each active demo clinic that has the category and unit (run the unit and category
 * seeders first). Local and testing only; an existing SKU is left as it is and each insert is audited.
 */
class InventoryItemSeeder extends Seeder
{
    /** sku => [name, category code, unit code, lot tracking, expiry tracking] */
    public const ITEMS = [
        'GLOVE-M' => ['Examination gloves, medium', 'PROTECTIVE_EQUIPMENT', 'box', true, true],
        'MASK-SURG' => ['Surgical masks', 'PROTECTIVE_EQUIPMENT', 'box', true, true],
        'ANES-LIDO' => ['Lidocaine anaesthetic cartridges', 'CONSUMABLES', 'pcs', true, true],
        'COMP-A2' => ['Composite resin, shade A2', 'CONSUMABLES', 'g', true, true],
        'MIRROR' => ['Mouth mirror', 'INSTRUMENTS', 'pcs', false, false],
        'ALGINATE' => ['Alginate impression material', 'LAB_MATERIALS', 'kg', true, true],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Inventory items are seeded only in local and testing environments.');

            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (Clinic::query()->where('status', ClinicStatus::Active)->pluck('id') as $clinic) {
                foreach (self::ITEMS as $sku => [$name, $category, $unit, $lot, $expiry]) {
                    $categoryId = DB::table('inventory_categories')->where(['clinic_id' => $clinic, 'code' => $category])->whereNull('deleted_at')->value('id');
                    if ($categoryId === null || ! DB::table('measurement_units')->where('code', $unit)->whereNull('deleted_at')->exists()
                        || InventoryItem::withTrashed()->where('clinic_id', $clinic)->where('sku', $sku)->exists()) {
                        continue;
                    }
                    $item = new InventoryItem(['sku' => $sku, 'name' => $name, 'category_id' => $categoryId, 'base_unit_code' => $unit,
                        'lot_tracking' => $lot, 'expiry_tracking' => $expiry]);
                    $item->clinic_id = $clinic;
                    $item->save();
                    $audit->record('clinic.inventory_item_created', 'inventory_item', $item->id, source: 'console', clinicId: $clinic);
                }
            }
        });
    }
}
