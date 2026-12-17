<?php

namespace Database\Factories\Patients;

use App\Enums\PatientAccessAction;
use App\Enums\PatientAccessResult;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientAccessEvent;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

/**
 * Test fixtures only. An event can never be removed, so none is made outside in-memory SQLite.
 *
 * @extends Factory<PatientAccessEvent>
 */
class PatientAccessEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'action' => PatientAccessAction::PatientViewed,
            'result' => PatientAccessResult::Allowed,
            'purpose' => PatientAccessAction::PatientViewed->purpose(),
            'occurred_at' => now('UTC')->toImmutable(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PatientAccessEvent $event): void {
            $connection = $event->getConnection();
            if (! app()->environment('testing') || app()->configurationIsCached()
                || $connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:'
                || $connection->selectOne('PRAGMA database_list')->file !== ''
                || (int) $connection->selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
                throw new LogicException('Patient access event fixtures require in-memory SQLite with foreign keys enabled.');
            }

            if (! $event->patient()->exists() || ! $event->branch()->exists()
                || ! $event->actor()->where('scope', 'clinic')->exists()) {
                throw new LogicException('Event fixtures require same-clinic parents and a clinic account.');
            }
        });
    }

    public function forContext(Patient $patient, ClinicBranch $branch, User $actor): static
    {
        return $this->state([
            'clinic_id' => $patient->getAttribute('clinic_id'),
            'branch_id' => $branch->getKey(),
            'patient_id' => $patient->getKey(),
            'user_id' => $actor->getKey(),
        ]);
    }

    /** Sets the action together with its one approved purpose. */
    public function action(PatientAccessAction $action): static
    {
        return $this->state(['action' => $action, 'purpose' => $action->purpose()]);
    }

    public function denied(): static
    {
        return $this->state(['result' => PatientAccessResult::Denied]);
    }
}
