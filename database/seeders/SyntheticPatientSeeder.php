<?php

namespace Database\Seeders;

use App\Enums\BirthDatePrecision;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SyntheticPatientSeeder extends Seeder
{
    public function run(): void
    {
        $connection = DB::connection();
        if (! app()->environment('testing') || app()->configurationIsCached()
            || $connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:'
            || $connection->selectOne('PRAGMA database_list')->file !== ''
            || (int) $connection->selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
            throw new RuntimeException('Synthetic patients may only be seeded into isolated in-memory SQLite tests.');
        }

        $connection->transaction(function (): void {
            $actor = User::factory()->create();
            foreach (Clinic::factory()->count(2)->create() as $clinic) {
                $branch = new ClinicBranch(['name' => 'Synthetic registration branch']);
                $branch->forceFill(['clinic_id' => $clinic->id, 'code' => 'FIXTURE'])->saveOrFail();
                $factory = Patient::factory();
                $factory->registeredAt($branch, $actor, 'PT-000001')->create([
                    'preferred_locale_code' => $clinic->default_locale_code,
                ]);
                $partialDate = $factory->registeredAt($branch, $actor, 'PT-000002')->create([
                    'birth_date' => '2000-01-01',
                    'birth_date_precision' => BirthDatePrecision::Year,
                ]);
                $partialDate->forceFill(['status' => PatientStatus::Inactive])->saveOrFail();
            }
        });
    }
}
