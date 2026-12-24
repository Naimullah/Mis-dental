<?php

namespace App\Services\Patients;

use App\Enums\PatientContactRelationship;
use App\Enums\PatientContactType;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientContact;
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
 * Contact names, phone numbers and emails are personal data: every operation needs the
 * sensitive-patient-data permission in the operating branch, and no value is ever written to
 * the audit record or a message.
 */
final class PatientContactService
{
    public function __construct(
        private readonly BranchMembershipAccess $access,
        private readonly PatientBranchAccessPolicy $grantPolicy,
        private readonly AuditTrail $audit,
    ) {}

    /** @return Builder<PatientContact> */
    public function visible(User $actor, ClinicBranch $branch, int $patientId): Builder
    {
        $branch = $this->authorize($actor, $branch);
        $patient = $this->grantPolicy->clinicalPatients($branch)->findOrFail($patientId, ['id', 'clinic_id']);

        return $this->owned($patient);
    }

    /** @param array<string, mixed> $validated Input validated by PatientContactRequest. */
    public function create(User $actor, ClinicBranch $branch, int $patientId, array $validated): PatientContact
    {
        return $this->write($actor, $branch, $patientId, function (ClinicBranch $branch, Patient $patient) use ($actor, $validated) {
            $contact = new PatientContact;
            $contact->forceFill(['clinic_id' => $patient->getAttribute('clinic_id'), 'patient_id' => $patient->getKey()]);
            $this->apply($contact, $validated);
            $this->demoteOthers($actor, $branch, $contact);
            $this->save($contact);
            $this->record($actor, $branch, $contact, 'created');

            return $contact;
        });
    }

    /** @param array<string, mixed> $validated Input validated by PatientContactRequest. */
    public function update(User $actor, ClinicBranch $branch, int $patientId, int $contactId, array $validated): PatientContact
    {
        return $this->write($actor, $branch, $patientId, function (ClinicBranch $branch, Patient $patient) use ($actor, $contactId, $validated) {
            $contact = $this->owned($patient)->lockForUpdate()->findOrFail($contactId);
            $this->apply($contact, $validated);
            $changed = array_keys($contact->getDirty());
            if ($changed === []) {
                return $contact;
            }
            $this->demoteOthers($actor, $branch, $contact);
            $this->save($contact);
            $this->record($actor, $branch, $contact, 'updated', $changed);

            return $contact;
        });
    }

    public function remove(User $actor, ClinicBranch $branch, int $patientId, int $contactId): void
    {
        $this->write($actor, $branch, $patientId, function (ClinicBranch $branch, Patient $patient) use ($actor, $contactId) {
            $contact = $this->owned($patient)->lockForUpdate()->findOrFail($contactId);
            // A removed row gives up "primary", so restoring it can never displace the current one.
            $contact->is_primary = false;
            $this->save($contact);
            if ($contact->delete() !== true) {
                throw new RuntimeException('The contact removal was cancelled.');
            }
            $this->record($actor, $branch, $contact, 'removed');

            return $contact;
        });
    }

    public function restore(User $actor, ClinicBranch $branch, int $patientId, int $contactId): PatientContact
    {
        return $this->write($actor, $branch, $patientId, function (ClinicBranch $branch, Patient $patient) use ($actor, $contactId) {
            $contact = $this->owned($patient)->onlyTrashed()->lockForUpdate()->findOrFail($contactId);
            $this->refuseDuplicate($contact);
            if (! $contact->restore()) {
                throw new RuntimeException('The contact restore was cancelled.');
            }
            $this->record($actor, $branch, $contact, 'restored');

            return $contact;
        });
    }

    /** @param \Closure(ClinicBranch, Patient): PatientContact $write */
    private function write(User $actor, ClinicBranch $branch, int $patientId, \Closure $write): PatientContact
    {
        try {
            return DB::transaction(function () use ($actor, $branch, $patientId, $write): PatientContact {
                $branch = $this->authorize($actor, $branch, Permission::UPDATE_PATIENTS);
                $patient = $this->grantPolicy->clinicalPatients($branch)->lockForUpdate()->findOrFail($patientId);
                if (in_array($patient->status, [PatientStatus::Deceased, PatientStatus::Merged], true)) {
                    throw ValidationException::withMessages(['status' => __('This patient record is closed for editing.')]);
                }

                return $write($branch, $patient);
            }, 3);
        } catch (QueryException $exception) {
            // The database guard is the last word when two writers race; its message carries no value.
            if (str_contains($exception->getMessage(), 'UNIQUE constraint failed: patient_contacts.')
                || str_contains($exception->getMessage(), 'patient_contacts_primary_unique')) {
                throw ValidationException::withMessages(['is_primary' => __('This patient already has a primary contact.')]);
            }
            if (str_contains($exception->getMessage(), 'duplicate patient contact') || (string) $exception->getCode() === '23505') {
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

    /** @return Builder<PatientContact> */
    private function owned(Patient $patient): Builder
    {
        return PatientContact::query()
            ->where('clinic_id', $patient->getAttribute('clinic_id'))
            ->where('patient_id', $patient->getKey());
    }

    /** @param array<string, mixed> $validated */
    private function apply(PatientContact $contact, array $validated): void
    {
        if (array_key_exists('contact_name', $validated)) {
            $name = PatientContactValue::name((string) $validated['contact_name']);
            if ($name === null) {
                throw ValidationException::withMessages(['contact_name' => __('Enter the contact\'s name.')]);
            }
            $contact->contact_name = $name;
        }
        if (array_key_exists('relationship', $validated)) {
            $contact->relationship = PatientContactRelationship::from((string) $validated['relationship']);
        }
        if (array_key_exists('contact_type', $validated)) {
            $contact->contact_type = PatientContactType::from((string) $validated['contact_type']);
        }
        if (array_key_exists('phone', $validated)) {
            $contact->phone_e164 = $this->optional($validated['phone'], PatientContactValue::phone(...), 'phone', __('Enter the phone number in international format, starting with + and the country code.'));
        }
        if (array_key_exists('email', $validated)) {
            $contact->email = $this->optional($validated['email'], PatientContactValue::email(...), 'email', __('Enter a valid email address.'));
        }
        foreach (['is_emergency', 'is_primary'] as $flag) {
            if (array_key_exists($flag, $validated)) {
                $contact->{$flag} = filter_var($validated[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }

        // Judged on the stored result so a partial update cannot leave the contact unreachable or incomplete.
        foreach (['contact_name', 'relationship', 'contact_type'] as $required) {
            if ($contact->getAttribute($required) === null) {
                throw ValidationException::withMessages([$required => __('This field is required.')]);
            }
        }
        if ($contact->phone_e164 === null && $contact->email === null) {
            throw ValidationException::withMessages(['phone' => __('Enter a phone number or an email address.')]);
        }
        if ($contact->isDirty(['contact_name', 'phone_e164', 'email'])) {
            $this->refuseDuplicate($contact);
        }
    }

    /** @param \Closure(string): ?string $normalize */
    private function optional(mixed $value, \Closure $normalize, string $field, string $message): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return $normalize((string) $value) ?? throw ValidationException::withMessages([$field => $message]);
    }

    /** Same name (any case, any script) and the same phone or email as another live contact of the patient. */
    private function refuseDuplicate(PatientContact $contact): void
    {
        $key = PatientContactValue::nameKey((string) $contact->contact_name);
        $others = PatientContact::query()
            ->where('clinic_id', $contact->clinic_id)
            ->where('patient_id', $contact->patient_id)
            ->when($contact->exists, fn (Builder $query) => $query->whereKeyNot($contact->getKey()))
            ->get();
        foreach ($others as $other) {
            if (PatientContactValue::nameKey((string) $other->contact_name) === $key
                && (($contact->phone_e164 !== null && $contact->phone_e164 === $other->phone_e164)
                    || ($contact->email !== null && $contact->email === $other->email))) {
                throw $this->duplicate();
            }
        }
    }

    private function duplicate(): ValidationException
    {
        return ValidationException::withMessages(['contact_name' => __('This patient already has that contact.')]);
    }

    private function demoteOthers(User $actor, ClinicBranch $branch, PatientContact $contact): void
    {
        if (! $contact->is_primary) {
            return;
        }
        $others = PatientContact::query()
            ->where('clinic_id', $contact->clinic_id)
            ->where('patient_id', $contact->patient_id)
            ->where('is_primary', true)
            ->when($contact->exists, fn (Builder $query) => $query->whereKeyNot($contact->getKey()))
            ->lockForUpdate()->get();
        foreach ($others as $other) {
            $other->is_primary = false;
            $this->save($other);
            $this->record($actor, $branch, $other, 'updated', ['is_primary']);
        }
    }

    private function save(PatientContact $contact): void
    {
        if (! $contact->save()) {
            throw new RuntimeException('The contact write was cancelled.');
        }
    }

    /** @param list<string> $changed Field names only: names, numbers and emails are personal data. */
    private function record(User $actor, ClinicBranch $branch, PatientContact $contact, string $event, array $changed = []): void
    {
        $eventId = $this->audit->record(
            'patient_contact.'.$event,
            'patient_contact',
            $contact->getKey(),
            $actor,
            clinicId: (int) $branch->clinic_id,
        );
        $this->audit->recordChanges($eventId, [
            'patient_id' => [null, (string) $contact->patient_id],
            'contact_type' => [null, $contact->contact_type?->value],
            'operating_branch_id' => [null, (string) $branch->getKey()],
            ...array_fill_keys(array_values(array_diff($changed, ['contact_type'])), [null, 'changed']),
        ]);
    }
}
