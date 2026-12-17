<?php

namespace Database\Factories\Patients;

use App\Enums\BirthDatePrecision;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Patient> */
class PatientFactory extends Factory
{
    public function definition(): array
    {
        return [
            'first_name' => 'Synthetic',
            'last_name' => 'Fixture',
            'birth_date_precision' => BirthDatePrecision::Unknown,
        ];
    }

    public function registeredAt(ClinicBranch $branch, User $actor, string $number): static
    {
        return $this->state([
            'clinic_id' => $branch->clinic_id,
            'registered_at_branch_id' => $branch->getKey(),
            'created_by' => $actor->getKey(),
            'patient_no' => $number,
        ]);
    }
}
