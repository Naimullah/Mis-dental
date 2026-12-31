<?php

namespace Database\Seeders\Patients;

use App\Models\Patients\PatientAddress;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Opt-in demo data: one clearly fictional current address for each demo patient that has none. Local/testing only;
 * idempotent; a signed console audit per insert (no address text), rolled back together if audit storage fails.
 * Run with: php artisan db:seed --class="Database\Seeders\Patients\DemoPatientAddressSeeder"
 */
class DemoPatientAddressSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo patient addresses may only be seeded in local or testing environments.');
        }

        $area = DB::table('administrative_areas')->where('country_code', 'AF')->where('is_active', true)->orderBy('id')->first();
        if ($area === null) {
            $this->command?->warn('No active Afghan area found: demo addresses were skipped.');

            return;
        }

        DB::transaction(function () use ($audit, $area): void {
            $clinicIds = DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id');
            $patients = DB::table('patients')->whereIn('clinic_id', $clinicIds)->where('status', 'active')
                ->where('first_name', 'Demo')->orderBy('id')->get(['id', 'clinic_id']);

            foreach ($patients as $patient) {
                $key = ['clinic_id' => $patient->clinic_id, 'patient_id' => $patient->id];
                if (PatientAddress::query()->where($key)->exists()) {
                    continue;
                }
                $now = now()->utc();
                $address = PatientAddress::query()->forceCreate($key + [
                    'address_type' => 'current', 'country_code' => $area->country_code, 'administrative_area_id' => $area->id,
                    'city_or_locality' => 'Demo City', 'street_address' => 'Demo street', 'valid_from' => $now, 'created_at' => $now,
                ]);
                $audit->record('patient_address.created', 'patient_address', $address->getKey(),
                    source: 'console', clinicId: (int) $patient->clinic_id);
            }
        });
    }
}
