<?php

namespace Database\Seeders\Finance;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Finance\InventoryCategory;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class InventoryCategorySeeder extends Seeder
{
    public const CATEGORIES = [
        'CONSUMABLES' => 'Consumables',
        'INSTRUMENTS' => 'Instruments',
        'EQUIPMENT' => 'Equipment',
        'LAB_MATERIALS' => 'Laboratory materials',
        'PROTECTIVE_EQUIPMENT' => 'Protective equipment',
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Inventory categories are seeded only in local and testing environments.');

            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (Clinic::query()->where('status', ClinicStatus::Active)->pluck('id') as $clinicId) {
                foreach (self::CATEGORIES as $code => $name) {
                    if (InventoryCategory::withTrashed()->where('clinic_id', $clinicId)->where('code', $code)->exists()) {
                        continue;
                    }
                    $category = new InventoryCategory(['code' => $code, 'name' => $name]);
                    $category->clinic_id = $clinicId;
                    $category->save();
                    $audit->record('clinic.inventory_category_created', 'inventory_category', $category->id, source: 'console', clinicId: $clinicId);
                }
            }
        });
    }
}
