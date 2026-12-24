<?php

namespace Database\Seeders\Inventory;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\StockLocation;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class StockLocationSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Stock locations are seeded only in local and testing environments.');

            return;
        }
        DB::transaction(function () use ($audit): void {
            foreach (Clinic::query()->where('status', ClinicStatus::Active)->get() as $clinic) {
                $branches = ClinicBranch::query()->where('clinic_id', $clinic->id)->where('status', BranchStatus::Active)->orderBy('id')->get();
                foreach ($branches as $index => $branch) {
                    $code = $branches->count() === 1 ? 'MAIN_STORE' : 'MAIN_STORE_'.$branch->id;
                    if (StockLocation::withTrashed()->where('clinic_id', $clinic->id)->where('code', $code)->exists()) {
                        continue;
                    }
                    $location = new StockLocation(['code' => $code, 'name' => 'Main stockroom', 'location_type' => 'stockroom']);
                    $location->clinic_id = $clinic->id;
                    $location->branch_id = $branch->id;
                    $location->save();
                    $audit->record('stock_location.seeded', 'stock_location', $location->id, source: 'console', clinicId: $clinic->id);
                }
            }
        });
    }
}
