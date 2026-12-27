<?php

namespace Database\Seeders\Laboratory;

use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryService;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: one made-up service for each demo laboratory. Local and test only. */
final class LaboratoryServiceSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            if (! DB::table('currencies')->where(['code' => 'AFN', 'is_active' => true])->exists()) {
                return;
            }
            foreach (DentalLaboratory::where('code', 'DEMO-LAB')->get() as $laboratory) {
                $identity = ['clinic_id' => $laboratory->clinic_id, 'code' => 'DEMO-CROWN'];
                if (LaboratoryService::withTrashed()->where($identity)->exists()) {
                    continue;
                }
                $service = new LaboratoryService(['name' => 'Demo crown (not a real price)', 'default_price' => '1000', 'currency_code' => 'AFN']);
                if (! $service->forceFill($identity + ['laboratory_id' => $laboratory->id])->save()) {
                    throw new \RuntimeException('Laboratory service seed cancelled.');
                }
                $audit->record('clinic.laboratory_service_seeded', 'laboratory_service', $service->id, source: 'console', clinicId: $laboratory->clinic_id, scope: 'clinic');
            }
        });
    }
}
