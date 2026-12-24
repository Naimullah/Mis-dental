<?php

namespace App\Services\Patients;

use App\Enums\PatientCommunicationType;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientCommunicationMethod;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Policies\PatientBranchAccessPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Contact values are personal data: every operation needs the sensitive-patient-data permission
 * in the operating branch, and no value is ever written to the audit record or a message.
 */
final class PatientCommunicationMethodService
{
    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly PatientBranchAccessPolicy $grantPolicy,
        private readonly AuditTrail $audit,
        private readonly PatientVerification $verification,
    ) {}

    /** @return Builder<PatientCommunicationMethod> */
    public function visible(User $actor, ClinicBranch $branch, int $patientId): Builder
    {
        $branch = $this->authorize($actor, $branch);
        $patient = $this->grantPolicy->clinicalPatients($branch)->findOrFail($patientId, ['id', 'clinic_id']);

        return $this->owned($patient);
    }

    /** @param array<string, mixed> $validated Input validated by PatientCommunicationMethodRequest. */
    public function create(User $actor, ClinicBranch $branch, int $patientId, array $validated): PatientCommunicationMethod
    {
        return $this->write($actor, $branch, $patientId, function (ClinicBranch $branch, Patient $patient) use ($actor, $validated) {
            $method = new PatientCommunicationMethod;
            $method->forceFill(['clinic_id' => $patient->getAttribute('clinic_id'), 'patient_id' => $patient->getKey()]);
            $this->apply($method, $patient, $validated);
            $this->demoteOthers($actor, $branch, $method);
            $this->save($method);
            $this->record($actor, $branch, $method, 'created');

            return $method;
        });
    }

    /** @param array<string, mixed> $validated Input validated by PatientCommunicationMethodRequest. */
    public function update(User $actor, ClinicBranch $branch, int $patientId, int $methodId, array $validated): PatientCommunicationMethod
    {
        return $this->write($actor, $branch, $patientId, function (ClinicBranch $branch, Patient $patient) use ($actor, $methodId, $validated) {
            $method = $this->owned($patient)->lockForUpdate()->findOrFail($methodId);
            $this->apply($method, $patient, $validated);
            $changed = array_keys($method->getDirty());
            if ($changed === []) {
                return $method;
            }
            // A changed address or number is no longer the one that was verified.
            if (array_intersect($changed, ['method_type', 'value', 'normalized_value']) !== []) {
                $this->verification->invalidate($method);
            }
            $this->demoteOthers($actor, $branch, $method);
            $this->save($method);
            $this->record($actor, $branch, $method, 'updated', $changed);

            return $method;
        });
    }

    public function remove(User $actor, ClinicBranch $branch, int $patientId, int $methodId): void
    {
        $this->write($actor, $branch, $patientId, function (ClinicBranch $branch, Patient $patient) use ($actor, $methodId) {
            $method = $this->owned($patient)->lockForUpdate()->findOrFail($methodId);
            // A removed row gives up "primary", so restoring it can never displace the current one.
            $this->verification->invalidate($method);
            $method->is_primary = false;
            $this->save($method);
            if ($method->delete() !== true) {
                throw new RuntimeException('The contact method removal was cancelled.');
            }
            $this->record($actor, $branch, $method, 'removed');

            return $method;
        });
    }

    public function restore(User $actor, ClinicBranch $branch, int $patientId, int $methodId): PatientCommunicationMethod
    {
        return $this->write($actor, $branch, $patientId, function (ClinicBranch $branch, Patient $patient) use ($actor, $methodId) {
            $method = $this->owned($patient)->onlyTrashed()->lockForUpdate()->findOrFail($methodId);
            $this->refuseDuplicate($method);
            if (! $method->restore()) {
                throw new RuntimeException('The contact method restore was cancelled.');
            }
            $this->record($actor, $branch, $method, 'restored');

            return $method;
        });
    }

    /** @param \Closure(ClinicBranch, Patient): PatientCommunicationMethod $write */
    private function write(User $actor, ClinicBranch $branch, int $patientId, \Closure $write): PatientCommunicationMethod
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $patientId, $write): PatientCommunicationMethod {
                $branch = $this->authorize($actor, $branch, Permission::UPDATE_PATIENTS);
                $patient = $this->grantPolicy->clinicalPatients($branch)->lockForUpdate()->findOrFail($patientId);
                if (in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['status' => __('This patient record is closed for editing.')]);
                }

                return $write($branch, $patient);
            }, 3);
        } catch (QueryException $exception) {
            // The database guard is the last word when two writers race; its message carries no value.
            if ((string) $exception->getCode() === '23505' || str_contains($exception->getMessage(), 'duplicate patient communication method')
                || str_contains($exception->getMessage(), 'UNIQUE constraint failed: patient_communication_methods')) {
                throw $this->duplicate();
            }
            throw $exception;
        }
    }

    private function authorize(User $actor, ClinicBranch $branch, string ...$required): ClinicBranch
    {
        $branch = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->id)->firstOrFail();
        $granted = $this->access->permissions($actor, $branch);
        abort_if(array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, ...$required], $granted) !== [], 403);

        return $branch;
    }

    /** @return Builder<PatientCommunicationMethod> */
    private function owned(Patient $patient): Builder
    {
        return PatientCommunicationMethod::query()
            ->where('clinic_id', $patient->getAttribute('clinic_id'))
            ->where('patient_id', $patient->getKey());
    }

    /** @param array<string, mixed> $validated */
    private function apply(PatientCommunicationMethod $method, Patient $patient, array $validated): void
    {
        $type = isset($validated['method_type'])
            ? PatientCommunicationType::from((string) $validated['method_type'])
            : $method->method_type;
        $value = trim((string) ($validated['value'] ?? $method->value));
        $normalized = $type === null ? null : PatientCommunicationValue::normalize($type, $value);
        if ($type === null || $normalized === null) {
            throw ValidationException::withMessages(['value' => __('This contact value is not valid for the selected type.')]);
        }

        $method->method_type = $type;
        $method->value = $value;
        $method->normalized_value = $normalized;
        if (array_key_exists('is_primary', $validated)) {
            $method->is_primary = filter_var($validated['is_primary'], FILTER_VALIDATE_BOOLEAN);
        }
        if ($method->isDirty(['method_type', 'normalized_value'])) {
            $this->refuseDuplicate($method);
        }
    }

    private function refuseDuplicate(PatientCommunicationMethod $method): void
    {
        $exists = PatientCommunicationMethod::query()
            ->where('clinic_id', $method->clinic_id)
            ->where('patient_id', $method->patient_id)
            ->where('method_type', $method->method_type?->value)
            ->where('normalized_value', $method->normalized_value)
            ->when($method->exists, fn (Builder $query) => $query->whereKeyNot($method->getKey()))
            ->exists();
        if ($exists) {
            throw $this->duplicate();
        }
    }

    private function duplicate(): ValidationException
    {
        return ValidationException::withMessages(['value' => __('This patient already has that contact method.')]);
    }

    private function demoteOthers(User $actor, ClinicBranch $branch, PatientCommunicationMethod $method): void
    {
        if (! $method->is_primary) {
            return;
        }
        $others = PatientCommunicationMethod::query()
            ->where('clinic_id', $method->clinic_id)
            ->where('patient_id', $method->patient_id)
            ->where('method_type', $method->method_type?->value)
            ->where('is_primary', true)
            ->when($method->exists, fn (Builder $query) => $query->whereKeyNot($method->getKey()))
            ->lockForUpdate()->get();
        foreach ($others as $other) {
            $other->is_primary = false;
            $this->save($other);
            $this->record($actor, $branch, $other, 'updated', ['is_primary']);
        }
    }

    public function sendCode(User $actor, ClinicBranch $branch, int $patientId, int $methodId): void
    {
        $code = (string)random_int(100000,999999);
        $method = $this->write($actor,$branch,$patientId,function (ClinicBranch $branch, Patient $patient) use ($actor,$methodId,$code) {
            $this->authorize($actor,$branch,Permission::VERIFY_PATIENT_CONTACT);
            $method = $this->owned($patient)->lockForUpdate()->findOrFail($methodId);
            $this->verification->issue($method,$code);
            $this->record($actor,$branch,$method,'verification_requested');
            return $method;
        });
        $this->verification->deliver($method,$code);
    }

    public function confirmCode(User $actor, ClinicBranch $branch, int $patientId, int $methodId, string $code): void
    {
        $verified = false;
        $this->write($actor,$branch,$patientId,function (ClinicBranch $branch, Patient $patient) use ($actor,$methodId,$code,&$verified) {
            $this->authorize($actor,$branch,Permission::VERIFY_PATIENT_CONTACT);
            $method = $this->owned($patient)->lockForUpdate()->findOrFail($methodId);
            $verified = $this->verification->consume($method,$code);
            if ($verified) {
                $method->verified_at = now()->utc();
                $this->save($method);
                $this->record($actor,$branch,$method,'verified',['verified_at']);
            } else {
                $this->record($actor,$branch,$method,'verification_failed');
            }
            return $method;
        });
        // Commit the failed attempt before returning the validation error.
        if (!$verified) {
            throw ValidationException::withMessages(['verification_code'=>__('Invalid or expired verification code.')]);
        }
    }

    private function save(PatientCommunicationMethod $method): void
    {
        if (! $method->save()) {
            throw new RuntimeException('The contact method write was cancelled.');
        }
    }

    /** @param list<string> $changed Field names only: values are personal data. */
    private function record(User $actor, ClinicBranch $branch, PatientCommunicationMethod $method, string $event, array $changed = []): void
    {
        $eventId = $this->audit->record(
            'patient_communication_method.'.$event,
            'patient_communication_method',
            $method->getKey(),
            $actor,
            clinicId: (int) $branch->clinic_id,
        );
        $this->audit->recordChanges($eventId, [
            'patient_id' => [null, (string) $method->patient_id],
            'method_type' => [null, $method->method_type?->value],
            'operating_branch_id' => [null, (string) $branch->getKey()],
            ...array_fill_keys(array_values(array_diff($changed, ['method_type'])), [null, 'changed']),
        ]);
    }
}
