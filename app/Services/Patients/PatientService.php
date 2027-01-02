<?php

namespace App\Services\Patients;

use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\PatientDuplicateReviewPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PatientService
{
    private const DEMOGRAPHICS = [
        'first_name', 'last_name', 'father_name', 'gender_code', 'birth_date',
        'birth_date_precision', 'occupation', 'blood_group', 'preferred_locale_code',
    ];

    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly PatientNumberAllocator $numbers,
        private readonly AuditTrail $audit,
        private readonly PatientBranchAccessPolicy $grantPolicy,
        private readonly PatientDuplicateReviewPolicy $reviewPolicy,
        private readonly PatientDuplicateReviewService $reviews,
    ) {}

    /**
     * @param  array<string, mixed>  $validated  Demographics validated by StorePatientRequest.
     * @return array{patient: Patient, likelyDuplicate: bool}
     */
    public function register(User $actor, ClinicBranch $branch, array $validated): array
    {
        return DB::transaction(function () use ($actor, $branch, $validated): array {
            $branch = $this->authorize($actor, $branch, Permission::CREATE_PATIENTS);
            $patient = new Patient;
            $patient->forceFill([
                ...$this->demographics($validated),
                'clinic_id' => $branch->clinic_id,
                'registered_at_branch_id' => $branch->getKey(),
                'patient_no' => $this->numbers->allocate((int) $branch->clinic_id),
                'created_by' => $actor->getKey(),
            ]);
            $this->save($patient);
            $this->record($actor, $branch, $patient, 'registered');

            return ['patient' => $patient, 'likelyDuplicate' => $this->hasLikelyDuplicate($actor, $branch, $patient)];
        }, 3);
    }

    /** @param array<string, mixed> $validated Demographics validated by UpdatePatientRequest. */
    public function update(User $actor, ClinicBranch $branch, int $patientId, array $validated): Patient
    {
        return DB::transaction(function () use ($actor, $branch, $patientId, $validated): Patient {
            $branch = $this->authorize(
                $actor,
                $branch,
                Permission::UPDATE_PATIENTS,
                Permission::VIEW_SENSITIVE_PATIENT_DATA,
            );
            $patient = $this->grantPolicy->clinicalPatients($branch)->lockForUpdate()->findOrFail($patientId);
            if (in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                throw ValidationException::withMessages(['status' => __('This patient record is closed for editing.')]);
            }

            $patient->forceFill($this->demographics($validated));
            $changed = array_keys($patient->getDirty());
            if ($changed !== []) {
                $patient->updated_by = $actor->getKey();
                $this->save($patient);
                $this->record($actor, $branch, $patient, 'updated', array_fill_keys($changed, [null, 'changed']));
            }

            return $patient;
        }, 3);
    }

    public function deactivate(User $actor, ClinicBranch $branch, int $patientId): void
    {
        $this->transition($actor, $branch, $patientId, PatientStatus::Inactive, 'deactivated');
    }

    public function reactivate(User $actor, ClinicBranch $branch, int $patientId): void
    {
        $this->transition($actor, $branch, $patientId, PatientStatus::Active, 'reactivated');
    }

    public function markDeceased(User $actor, ClinicBranch $branch, int $patientId): void
    {
        $this->transition($actor, $branch, $patientId, PatientStatus::Deceased, 'marked_deceased');
    }

    private function hasLikelyDuplicate(User $actor, ClinicBranch $branch, Patient $registered): bool
    {
        $granted = $this->access->permissions($actor, $branch);
        if (array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA], $granted) !== []) {
            return false;
        }

        $canOpen = $this->reviewPolicy->abilities($granted)['create'];
        $patients = $this->branchPatients($branch);
        $first = self::searchName($registered->first_name);
        $last = self::searchName($registered->last_name);
        $found = false;
        foreach ($patients->whereKeyNot($registered->getKey())->select('patients.id', 'patients.patient_no', 'patients.first_name', 'patients.last_name')->lazyById() as $candidate) {
            if (self::searchName($candidate->first_name) === $first && self::searchName($candidate->last_name) === $last) {
                if (! $canOpen) {
                    return true;
                }
                $this->reviews->open($actor, $branch, $registered->getKey(), $candidate->getAttribute('patient_no'));
                $found = true;
            }
        }

        return $found;
    }

    public static function searchName(string $value): string
    {
        $normalized = SafeText::normalize($value);

        return mb_convert_case(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized, MB_CASE_FOLD, 'UTF-8');
    }

    private function transition(User $actor, ClinicBranch $branch, int $patientId, PatientStatus $next, string $event): void
    {
        DB::transaction(function () use ($actor, $branch, $patientId, $next, $event): void {
            $branch = $this->authorize($actor, $branch, Permission::UPDATE_PATIENTS);
            $patient = $this->branchPatients($branch)->lockForUpdate()->findOrFail($patientId);
            $previous = $patient->status;
            if (! $previous->canMoveTo($next)) {
                throw ValidationException::withMessages(['status' => __('This patient status change is not allowed.')]);
            }
            $patient->status = $next;
            $patient->updated_by = $actor->getKey();
            $this->save($patient);
            $this->record($actor, $branch, $patient, $event, ['status' => [$previous->value, $next->value]]);
        }, 3);
    }

    private function authorize(User $actor, ClinicBranch $branch, string ...$required): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->id)->firstOrFail();
        $granted = $this->access->permissions($actor, $branch);
        abort_if(array_diff([Permission::VIEW_PATIENTS, ...$required], $granted) !== [], 403);

        return $branch;
    }

    /** @return Builder<Patient> */
    private function branchPatients(ClinicBranch $branch): Builder
    {
        return Patient::query()
            ->where('clinic_id', $branch->clinic_id)
            ->where('registered_at_branch_id', $branch->getKey());
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function demographics(array $validated): array
    {
        return array_intersect_key($validated, array_flip(self::DEMOGRAPHICS));
    }

    private function save(Patient $patient): void
    {
        if (! $patient->save()) {
            throw new RuntimeException('The patient write was cancelled.');
        }
    }

    /** @param array<string, array{0: string|null, 1: string|null}> $changes */
    private function record(User $actor, ClinicBranch $branch, Patient $patient, string $event, array $changes = []): void
    {
        $eventId = $this->audit->record(
            'patient.'.$event,
            'patient',
            $patient->getKey(),
            $actor,
            clinicId: (int) $branch->clinic_id,
        );
        $this->audit->recordChanges($eventId, [
            'registered_at_branch_id' => [null, (string) $patient->registered_at_branch_id],
            'operating_branch_id' => [null, (string) $branch->getKey()],
            ...$changes,
        ]);
    }
}
