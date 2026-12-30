<?php

namespace Database\Seeders\Inventory;

use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\TreatmentMaterialUsage;
use App\Models\TreatmentPlans\TreatmentSession;
use App\Services\Inventory\MaterialUsageAudit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class TreatmentMaterialUsageSeeder extends Seeder
{
    public function run(MaterialUsageAudit $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }
        DB::transaction(function () use ($audit): void {
            $branches = DB::table('clinic_branches as b')->join('clinics as c', 'c.id', '=', 'b.clinic_id')
                ->join('currencies as m', 'm.code', '=', 'b.currency_code')
                ->whereIn('c.code', ['DEMO-KABUL', 'DEMO-HERAT'])->where('c.status', 'active')->where('b.status', 'active')
                ->where('m.is_active', true)->get(['b.id', 'b.clinic_id', 'm.code', 'm.minor_units']);
            foreach ($branches as $branch) {
                $session = TreatmentSession::where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->id)
                    ->where('clinical_notes', 'Demo session note in progress (fictional).')->where('status', 'in_progress')->lockForUpdate()->first();
                if (! $session || TreatmentMaterialUsage::where('clinic_id', $branch->clinic_id)->where('session_id', $session->id)->exists()) {
                    continue;
                }
                $item = InventoryItem::where('clinic_id', $branch->clinic_id)->where('sku', 'MIRROR')
                    ->where('is_active', true)->where('lot_tracking', false)->first();
                $location = DB::table('stock_locations')->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->id)
                    ->where('status', 'active')->whereNull('deleted_at')->orderBy('id')->value('id');
                if ($item && $location) {
                    $row = TreatmentMaterialUsage::factory()->forSession($session)->create(['item_id' => $item->id, 'stock_location_id' => $location]);
                    $audit->record($row, null, $branch->code, (int) $branch->minor_units, $item->base_unit_code);
                }
            }
        });
    }
}
