<?php

namespace Database\Factories\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

/** @extends Factory<PatientBranchAccess> */
class PatientBranchAccessFactory extends Factory
{
    public function definition(): array
    {
        $now = now('UTC')->toImmutable();

        return [
            'grant_basis' => 'manual_approval',
            'purpose' => 'care',
            'grant_status' => 'active',
            'granted_at' => $now,
            'expires_at' => $now->addDay(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PatientBranchAccess $grant): void {
            $connection = $grant->getConnection();
            if (! app()->environment('testing') || app()->configurationIsCached()
                || $connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:'
                || $connection->selectOne('PRAGMA database_list')->file !== ''
                || (int) $connection->selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
                throw new LogicException('Patient branch grant fixtures require in-memory SQLite with foreign keys enabled.');
            }

            if (! $grant->patient()->exists() || ! $grant->branch()->exists()
                || ! $grant->grantedBy()->where('scope', 'clinic')->where('is_active', true)->exists()) {
                throw new LogicException('Grant fixtures require same-clinic parents and an active clinic granting user.');
            }
        });
    }

    public function forContext(Patient $patient, ClinicBranch $branch, User $grantor): static
    {
        return $this->state([
            'clinic_id' => $patient->clinic_id,
            'patient_id' => $patient->getKey(),
            'branch_id' => $branch->getKey(),
            'granted_by' => $grantor->getKey(),
        ]);
    }
}
