<?php

namespace Database\Seeders\Inventory;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Enums\StockLocationStatus;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryReorderPolicy;
use App\Models\Inventory\StockLocation;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class InventoryReorderPolicySeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (Clinic::where('status', ClinicStatus::Active)->get() as $clinic) {
                $item = InventoryItem::where('clinic_id', $clinic->id)->where('is_active', true)->orderBy('id')->first();
                if (! $item) {
                    continue;
                }
                $locations = StockLocation::where('clinic_id', $clinic->id)->where('status', StockLocationStatus::Active)
                    ->whereIn('branch_id', DB::table('clinic_branches')->where('clinic_id', $clinic->id)
                        ->where('status', BranchStatus::Active->value)->select('id'))->orderBy('id')->get();
                foreach ($locations as $location) {
                    $identity = ['clinic_id' => $clinic->id, 'item_id' => $item->id, 'stock_location_id' => $location->id];
                    if (InventoryReorderPolicy::withTrashed()->where($identity)->exists()) {
                        continue;
                    }
                    $policy = new InventoryReorderPolicy(['minimum_quantity' => '5', 'reorder_quantity' => '10']);
                    if (! $policy->forceFill($identity)->save()) {
                        throw new \RuntimeException('Reorder policy seed cancelled.');
                    }
                    $audit->record('clinic.reorder_policy_seeded', 'inventory_reorder_policy', $policy->id,
                        source: 'console', clinicId: $clinic->id, scope: 'clinic');
                }
            }
        });
    }
}
