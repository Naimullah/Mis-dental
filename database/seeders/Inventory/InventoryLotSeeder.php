<?php

namespace Database\Seeders\Inventory;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class InventoryLotSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }
        foreach (Clinic::where('status', ClinicStatus::Active)->pluck('id') as $clinic) {
            DB::transaction(function () use ($audit, $clinic): void {
                $item = InventoryItem::where('clinic_id', $clinic)->where('sku', 'GLOVE-M')
                    ->where('is_active', true)->where('lot_tracking', true)->lockForUpdate()->first();
                if (! $item || InventoryLot::withTrashed()->where('clinic_id', $clinic)->where('item_id', $item->id)
                    ->whereRaw("lower(lot_code) = 'demo-gloves'")->exists()) {
                    return;
                }
                $lot = InventoryLot::factory()->forItem($item)->create(['lot_code' => 'DEMO-GLOVES']);
                $audit->record('clinic.inventory_lot_created', 'inventory_lot', $lot->id, source: 'console', clinicId: $clinic);
            });
        }
    }
}
