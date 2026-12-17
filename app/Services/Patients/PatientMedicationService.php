<?php

namespace App\Services\Patients;

use App\Enums\PatientMedicationStatus;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientMedication;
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
 * Medications are sensitive clinical data: every operation needs patient view access, sensitive-data access and
 * the matching medication permission in the operating branch. Name, dose and frequency are stored exactly as
 * entered (trimmed only), never translated or rewritten, and never written to the audit record.
 * Status changes only through the named actions below.
 */
final class PatientMedicationService
{
    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly PatientBranchAccessPolicy $grantPolicy,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<PatientMedication> */
    public function visible(User $actor, ClinicBranch $branch, int $patientId): Builder
    {
        $branch = $this->authorize($actor, $branch, Permission::VIEW_PATIENT_MEDICATIONS);
        $patient = $this->grantPolicy->clinicalPatients($branch)->findOrFail($patientId, ['id', 'clinic_id']);

        return $this->owned($patient);
    }

    /** The patient header of the workflow page; the caller has already been authorised by the same checks as `visible`. */
    public function patient(User $actor, ClinicBranch $branch, int $patientId): Patient
    {
        $branch = $this->authorize($actor, $branch, Permission::VIEW_PATIENT_MEDICATIONS);

        return $this->grantPolicy->clinicalPatients($branch)->findOrFail($patientId, ['id', 'clinic_id', 'patient_no', 'first_name', 'last_name', 'status']);
    }

    /** @param array<string, mixed> $validated Input validated by PatientMedicationRequest. */
    public function create(User $actor, ClinicBranch $branch, int $patientId, array $validated): PatientMedication
    {
        return $this->write($actor, $branch, $patientId, Permission::CREATE_PATIENT_MEDICATIONS,
            function (ClinicBranch $branch, Patient $patient) use ($actor, $validated) {
                $medication = new PatientMedication;
                $medication->forceFill([
                    'clinic_id' => $patient->getAttribute('clinic_id'), 'patient_id' => $patient->getKey(),
                    'status' => PatientMedicationStatus::Active, 'recorded_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
                    'medication_name' => $this->text($validated, 'medication_name'),
                ]);
                $this->apply($medication, $validated);
                $this->save($medication);
                $this->record($actor, $branch, $medication, 'created');

                return $medication;
            });
    }

    /** @param array<string, mixed> $validated Input validated by PatientMedicationRequest. */
    public function update(User $actor, ClinicBranch $branch, int $patientId, int $medicationId, array $validated): PatientMedication
    {
        return $this->write($actor, $branch, $patientId, Permission::UPDATE_PATIENT_MEDICATIONS,
            function (ClinicBranch $branch, Patient $patient) use ($actor, $medicationId, $validated) {
                $medication = $this->owned($patient)->lockForUpdate()->findOrFail($medicationId);
                if ($medication->status === PatientMedicationStatus::EnteredInError) {
                    throw ValidationException::withMessages(['status' => __('A medication entered in error cannot be changed.')]);
                }
                if (array_key_exists('ended_on', $validated) && $medication->status !== PatientMedicationStatus::Stopped) {
                    throw ValidationException::withMessages(['ended_on' => __('Only a stopped medication has an end date. Use Stop.')]);
                }
                $this->apply($medication, $validated);
                $changed = array_keys($medication->getDirty());
                if ($changed === []) {
                    return $medication;
                }
                $medication->updated_by = $actor->getKey();
                $this->save($medication);
                $this->record($actor, $branch, $medication, 'updated', $changed);

                return $medication;
            });
    }

    /** @param string $endedOn Validated Y-m-d date. */
    public function stop(User $actor, ClinicBranch $branch, int $patientId, int $medicationId, string $endedOn): PatientMedication
    {
        return $this->move($actor, $branch, $patientId, $medicationId, PatientMedicationStatus::Stopped, 'stopped',
            function (PatientMedication $medication) use ($endedOn): void {
                $medication->setAttribute('ended_on', $endedOn);
            });
    }

    public function resume(User $actor, ClinicBranch $branch, int $patientId, int $medicationId): PatientMedication
    {
        return $this->move($actor, $branch, $patientId, $medicationId, PatientMedicationStatus::Active, 'resumed',
            function (PatientMedication $medication): void {
                $medication->setAttribute('ended_on', null);
            });
    }

    public function markEnteredInError(User $actor, ClinicBranch $branch, int $patientId, int $medicationId): PatientMedication
    {
        return $this->move($actor, $branch, $patientId, $medicationId, PatientMedicationStatus::EnteredInError, 'marked_entered_in_error');
    }

    /** @param (\Closure(PatientMedication): void)|null $prepare */
    private function move(User $actor, ClinicBranch $branch, int $patientId, int $medicationId, PatientMedicationStatus $next, string $event, ?\Closure $prepare = null): PatientMedication
    {
        return $this->write($actor, $branch, $patientId, Permission::UPDATE_PATIENT_MEDICATIONS,
            function (ClinicBranch $branch, Patient $patient) use ($actor, $medicationId, $next, $event, $prepare) {
                $medication = $this->owned($patient)->lockForUpdate()->findOrFail($medicationId);
                $from = $medication->status;
                if ($from === null || ! $from->canMoveTo($next)) {
                    throw ValidationException::withMessages(['status' => __('This medication cannot move to that status.')]);
                }
                $medication->status = $next;
                if ($prepare !== null) {
                    $prepare($medication);
                }
                if ($next === PatientMedicationStatus::Stopped
                    && ($medication->ended_on === null || $medication->started_on === null || $medication->ended_on < $medication->started_on)) {
                    throw ValidationException::withMessages(['ended_on' => __('The end date cannot be before the start date.')]);
                }
                $medication->updated_by = $actor->getKey();
                $this->save($medication);
                $this->record($actor, $branch, $medication, $event, [], $from);

                return $medication;
            });
    }

    /** @param \Closure(ClinicBranch, Patient): PatientMedication $write */
    private function write(User $actor, ClinicBranch $branch, int $patientId, string $permission, \Closure $write): PatientMedication
    {
        return DB::transaction(function () use ($actor, $branch, $patientId, $permission, $write): PatientMedication {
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
        abort_if(array_diff([
            Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::VIEW_PATIENT_MEDICATIONS, ...$required,
        ], $granted) !== [], 403);

        return $branch;
    }

    /** @return Builder<PatientMedication> */
    private function owned(Patient $patient): Builder
    {
        return PatientMedication::query()
            ->where('clinic_id', $patient->getAttribute('clinic_id'))
            ->where('patient_id', $patient->getKey());
    }

    /** @param array<string, mixed> $validated */
    private function apply(PatientMedication $medication, array $validated): void
    {
        foreach (['dose_text', 'frequency_text'] as $field) {
            if (array_key_exists($field, $validated)) {
                $medication->{$field} = $this->text($validated, $field);
            }
        }
        foreach (['started_on', 'ended_on'] as $field) {
            if (array_key_exists($field, $validated)) {
                $medication->setAttribute($field, (string) $validated[$field]);
            }
        }
        foreach (['medication_name', 'dose_text', 'frequency_text', 'started_on'] as $required) {
            if ($medication->getAttribute($required) === null) {
                throw ValidationException::withMessages([$required => __('This field is required.')]);
            }
        }
        if ($medication->ended_on !== null && $medication->started_on !== null && $medication->ended_on < $medication->started_on) {
            throw ValidationException::withMessages(['ended_on' => __('The end date cannot be before the start date.')]);
        }
    }

    /**
     * Trimmed only: no case change, translation or normalization of the clinical wording.
     *
     * @param  array<string, mixed>  $validated
     */
    private function text(array $validated, string $field): string
    {
        $value = SafeText::normalize((string) ($validated[$field] ?? ''));
        if ($value === '') {
            throw ValidationException::withMessages([$field => __('This field is required.')]);
        }

        return $value;
    }

    private function save(PatientMedication $medication): void
    {
        if (! $medication->save()) {
            throw new RuntimeException('The medication write was cancelled.');
        }
    }

    /** @param list<string> $changed Field names only: names, doses and schedules are sensitive clinical text. */
    private function record(User $actor, ClinicBranch $branch, PatientMedication $medication, string $event, array $changed = [], ?PatientMedicationStatus $from = null): void
    {
        $eventId = $this->audit->record(
            'patient_medication.'.$event,
            'patient_medication',
            $medication->getKey(),
            $actor,
            clinicId: (int) $branch->clinic_id,
        );
        $this->audit->recordChanges($eventId, [
            'patient_id' => [null, (string) $medication->patient_id],
            'operating_branch_id' => [null, (string) $branch->getKey()],
            ...($from === null ? [] : ['status' => [$from->value, $medication->status?->value]]),
            ...array_fill_keys(array_values(array_diff($changed, ['status'])), [null, 'changed']),
        ]);
    }
}
