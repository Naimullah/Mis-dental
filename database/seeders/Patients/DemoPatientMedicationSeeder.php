<?php

namespace Database\Seeders\Patients;

use App\Models\Patients\PatientMedication;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Opt-in demo data: for each demo patient one active and one stopped, clearly fictional placeholder.
 * No real drug names, doses or schedules. Local/testing only; idempotent; a signed console audit per insert
 * (no clinical text), and the whole batch rolls back if audit storage fails.
 * Run with: php artisan db:seed --class="Database\Seeders\Patients\DemoPatientMedicationSeeder"
 */
class DemoPatientMedicationSeeder extends Seeder
{
    /** [name, dose, frequency, started on, ended on] */
    private const PLACEHOLDERS = [
        ['Demo medication A', 'Demo dose', 'Demo schedule', '2026-01-05', null],
        ['Demo medication B', 'Demo dose', 'Demo schedule', '2026-01-10', '2026-02-10'],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo patient medications may only be seeded in local or testing environments.');
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo medications were skipped.');

            return;
        }

        DB::transaction(function () use ($audit, $actor): void {
            $clinicIds = DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id');
            $patients = DB::table('patients')->whereIn('clinic_id', $clinicIds)->where('status', 'active')
                ->where('first_name', 'Demo')->orderBy('id')->get(['id', 'clinic_id']);

            foreach ($patients as $patient) {
                foreach (self::PLACEHOLDERS as [$name, $dose, $frequency, $start, $end]) {
                    $exists = DB::table('patient_medications')->where([
                        'clinic_id' => $patient->clinic_id, 'patient_id' => $patient->id, 'medication_name' => $name,
                    ])->exists();
                    if ($exists) {
                        continue;
                    }

                    $medication = PatientMedication::query()->forceCreate([
                        'clinic_id' => $patient->clinic_id, 'patient_id' => $patient->id,
                        'medication_name' => $name, 'dose_text' => $dose, 'frequency_text' => $frequency,
                        'started_on' => $start, 'ended_on' => $end, 'status' => $end === null ? 'active' : 'stopped',
                        'recorded_by' => $actor,
                    ]);
                    $audit->record('patient_medication.created', 'patient_medication', $medication->getKey(),
                        source: 'console', clinicId: (int) $patient->clinic_id);
                }
            }
        });
    }
}
