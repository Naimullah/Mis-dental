<?php

namespace App\Services\Patients;

use App\Enums\PatientAllergySeverity;
use App\Enums\PatientAllergyStatus;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientAllergy;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Allergies are clinical data: every operation needs patient view access plus the matching allergy
 * permission in the operating branch, and no clinical text is ever written to the audit record.
 * Status and review date change only through the named actions below.
 */
final class PatientAllergyService
{
    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly PatientBranchAccessPolicy $grantPolicy,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<PatientAllergy> */
    public function visible(User $actor, ClinicBranch $branch, int $patientId): Builder
    {
        $branch = $this->authorize($actor, $branch, Permission::VIEW_PATIENT_ALLERGIES);
        $patient = $this->grantPolicy->clinicalPatients($branch)->findOrFail($patientId, ['id', 'clinic_id']);

        return $this->owned($patient);
    }

    /** @param array<string, mixed> $validated Input validated by PatientAllergyRequest. */
    public function create(User $actor, ClinicBranch $branch, int $patientId, array $validated): PatientAllergy
    {
        return $this->write($actor, $branch, $patientId, Permission::CREATE_PATIENT_ALLERGIES,
            function (ClinicBranch $branch, Patient $patient) use ($actor, $validated) {
                $allergy = new PatientAllergy;
                $allergy->forceFill([
                    'clinic_id' => $patient->getAttribute('clinic_id'), 'patient_id' => $patient->getKey(),
                    'status' => PatientAllergyStatus::Active, 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
                ]);
                $this->apply($allergy, $validated);
                $this->save($allergy);
                $this->record($actor, $branch, $allergy, 'created');

                return $allergy;
            });
    }

    /** @param array<string, mixed> $validated Input validated by PatientAllergyRequest. */
    public function update(User $actor, ClinicBranch $branch, int $patientId, int $allergyId, array $validated): PatientAllergy
    {
        return $this->write($actor, $branch, $patientId, Permission::UPDATE_PATIENT_ALLERGIES,
            function (ClinicBranch $branch, Patient $patient) use ($actor, $allergyId, $validated) {
                $allergy = $this->editable($patient, $allergyId);
                $this->apply($allergy, $validated);
                $changed = array_keys($allergy->getDirty());
                if ($changed === []) {
                    return $allergy;
                }
                $allergy->updated_by = $actor->getKey();
                $this->save($allergy);
                $this->record($actor, $branch, $allergy, 'updated', $changed);

                return $allergy;
            });
    }

    public function activate(User $actor, ClinicBranch $branch, int $patientId, int $allergyId): PatientAllergy
    {
        return $this->move($actor, $branch, $patientId, $allergyId, PatientAllergyStatus::Active, 'activated');
    }

    public function deactivate(User $actor, ClinicBranch $branch, int $patientId, int $allergyId): PatientAllergy
    {
        return $this->move($actor, $branch, $patientId, $allergyId, PatientAllergyStatus::Inactive, 'deactivated');
    }

    public function markEnteredInError(User $actor, ClinicBranch $branch, int $patientId, int $allergyId): PatientAllergy
    {
        return $this->move($actor, $branch, $patientId, $allergyId, PatientAllergyStatus::EnteredInError, 'marked_entered_in_error');
    }

    /** Dated clinical review; only an active allergy can be reviewed. */
    public function review(User $actor, ClinicBranch $branch, int $patientId, int $allergyId): PatientAllergy
    {
        return $this->write($actor, $branch, $patientId, Permission::UPDATE_PATIENT_ALLERGIES,
            function (ClinicBranch $branch, Patient $patient) use ($actor, $allergyId) {
                $allergy = $this->owned($patient)->lockForUpdate()->findOrFail($allergyId);
                if ($allergy->status !== PatientAllergyStatus::Active) {
                    throw ValidationException::withMessages(['status' => __('Only an active allergy can be reviewed.')]);
                }
                $allergy->reviewed_at = now();
                $allergy->updated_by = $actor->getKey();
                $this->save($allergy);
                $this->record($actor, $branch, $allergy, 'reviewed', ['reviewed_at']);

                return $allergy;
            });
    }

    private function move(User $actor, ClinicBranch $branch, int $patientId, int $allergyId, PatientAllergyStatus $next, string $event): PatientAllergy
    {
        return $this->write($actor, $branch, $patientId, Permission::UPDATE_PATIENT_ALLERGIES,
            function (ClinicBranch $branch, Patient $patient) use ($actor, $allergyId, $next, $event) {
                $allergy = $this->owned($patient)->lockForUpdate()->findOrFail($allergyId);
                $from = $allergy->status;
                if ($from === null || ! $from->canMoveTo($next)) {
                    throw ValidationException::withMessages(['status' => __('This allergy cannot move to that status.')]);
                }
                $allergy->status = $next;
                $allergy->updated_by = $actor->getKey();
                $this->save($allergy);
                $this->record($actor, $branch, $allergy, $event, ['status'], $from);

                return $allergy;
            });
    }

    /** @param \Closure(ClinicBranch, Patient): PatientAllergy $write */
    private function write(User $actor, ClinicBranch $branch, int $patientId, string $permission, \Closure $write): PatientAllergy
    {
        return DB::transaction(function () use ($actor, $branch, $patientId, $permission, $write): PatientAllergy {
            $branch = $this->authorize($actor, $branch, $permission);
            $patient = $this->grantPolicy->clinicalPatients($branch)->lockForUpdate()->findOrFail($patientId);
            if (in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                throw ValidationException::withMessages(['status' => __('This patient record is closed for editing.')]);
            }

            return $write($branch, $patient);
        }, 3);
    }

    private function authorize(User $actor, ClinicBranch $branch, string ...$required): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->id)->firstOrFail();
        $granted = $this->access->permissions($actor, $branch);
        abort_if(array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_PATIENT_ALLERGIES, ...$required], $granted) !== [], 403);

        return $branch;
    }

    /** @return Builder<PatientAllergy> */
    private function owned(Patient $patient): Builder
    {
        return PatientAllergy::query()
            ->where('clinic_id', $patient->getAttribute('clinic_id'))
            ->where('patient_id', $patient->getKey());
    }

    private function editable(Patient $patient, int $allergyId): PatientAllergy
    {
        $allergy = $this->owned($patient)->lockForUpdate()->findOrFail($allergyId);
        if ($allergy->status === PatientAllergyStatus::EnteredInError) {
            throw ValidationException::withMessages(['status' => __('An allergy entered in error cannot be changed.')]);
        }

        return $allergy;
    }

    /** @param array<string, mixed> $validated */
    private function apply(PatientAllergy $allergy, array $validated): void
    {
        foreach (['substance_name', 'reaction'] as $field) {
            if (array_key_exists($field, $validated)) {
                $value = SafeText::normalize((string) $validated[$field]);
                if ($value === '') {
                    throw ValidationException::withMessages([$field => __('This field is required.')]);
                }
                $allergy->{$field} = $value;
            }
        }
        if (array_key_exists('severity', $validated)) {
            $allergy->severity = PatientAllergySeverity::from((string) $validated['severity']);
        }
        foreach (['substance_name', 'reaction', 'severity'] as $required) {
            if ($allergy->getAttribute($required) === null) {
                throw ValidationException::withMessages([$required => __('This field is required.')]);
            }
        }
    }

    private function save(PatientAllergy $allergy): void
    {
        if (! $allergy->save()) {
            throw new RuntimeException('The allergy write was cancelled.');
        }
    }

    /** @param list<string> $changed Field names only: substances and reactions are clinical text. */
    private function record(User $actor, ClinicBranch $branch, PatientAllergy $allergy, string $event, array $changed = [], ?PatientAllergyStatus $from = null): void
    {
        if (in_array($event, ['updated', 'reviewed'], true)) {
            DB::table('patient_allergy_events')->insert([
                'clinic_id' => $branch->clinic_id, 'patient_id' => $allergy->patient_id,
                'allergy_id' => $allergy->id, 'action' => $event, 'actor_id' => $actor->id, 'occurred_at' => now()->utc(),
            ]);
        }
        $eventId = $this->audit->record(
            'patient_allergy.'.$event,
            'patient_allergy',
            $allergy->getKey(),
            $actor,
            clinicId: (int) $branch->clinic_id,
        );
        $this->audit->recordChanges($eventId, [
            'patient_id' => [null, (string) $allergy->patient_id],
            'operating_branch_id' => [null, (string) $branch->getKey()],
            ...($from === null ? [] : ['status' => [$from->value, $allergy->status?->value]]),
            ...array_fill_keys(array_values(array_diff($changed, ['status'])), [null, 'changed']),
        ]);
    }
}
