<?php

namespace Database\Seeders\Laboratory;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Laboratory\DentalLaboratory;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data, one laboratory per active clinic. Local and test only. */
final class DentalLaboratorySeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            if (! DB::table('countries')->where(['iso2' => 'AF', 'is_active' => true])->exists()) {
                return;
            }
            foreach (Clinic::where('status', ClinicStatus::Active)->get() as $clinic) {
                $identity = ['clinic_id' => $clinic->id, 'code' => 'DEMO-LAB'];
                if (DentalLaboratory::withTrashed()->where($identity)->exists()) {
                    continue;
                }
                $laboratory = new DentalLaboratory(['name' => 'Demo Dental Laboratory', 'country_code' => 'AF']);
                if (! $laboratory->forceFill($identity + ['created_at' => now()->utc()->format('Y-m-d H:i:s')])->save()) {
                    throw new \RuntimeException('Dental laboratory seed cancelled.');
                }
                $audit->record('clinic.dental_laboratory_seeded', 'dental_laboratory', $laboratory->id, source: 'console', clinicId: $clinic->id, scope: 'clinic');
            }
        });
    }
}
