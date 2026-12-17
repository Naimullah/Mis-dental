<?php

namespace App\Services\Clinics;

use App\Enums\ClinicLegalEntityStatus;
use App\Enums\ClinicLicenseStatus as Status;
use App\Enums\ClinicStatus;
use App\Enums\LicenseAppliesTo;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicLicense;
use App\Models\LicenseTypes\LicenseType;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ClinicLicenseService
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** Add (when $id is null) or edit a pending license. Audited without license numbers. */
    public function save(User $actor, Clinic $clinic, ?int $id, array $data): ClinicLicense
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_LICENSES);

        return DB::transaction(function () use ($actor, $clinic, $id, $data): ClinicLicense {
            $clinic = $this->openClinic($clinic);
            $license = $id === null ? $clinic->licenses()->make() : $clinic->licenses()->lockForUpdate()->findOrFail($id);

            if ($id === null) {
                $entity = $clinic->legalEntities()->lockForUpdate()->find($data['legal_entity_id']);
                if ($entity === null || $entity->registration_status === ClinicLegalEntityStatus::Retired) {
                    throw ValidationException::withMessages(['legal_entity_id' => __('Choose a legal entity of this clinic that is not retired.')]);
                }
                $type = LicenseType::query()->selectable($entity->country_code, LicenseAppliesTo::LegalEntity)
                    ->lockForUpdate()->find($data['license_type_id']);
                if ($type === null) {
                    throw ValidationException::withMessages(['license_type_id' => __('Choose an active legal entity license type for the entity country.')]);
                }
                $license->legal_entity_id = $entity->id;
                $license->license_type_id = $type->id;
            } else {
                $this->requirePending($license);
            }

            $taken = ClinicLicense::query()->where('license_type_id', $license->license_type_id)
                ->where('license_number', $data['license_number'])
                ->when($license->exists, fn ($query) => $query->whereKeyNot($license->id))->exists();
            if ($taken) {
                throw ValidationException::withMessages(['license_number' => __('This license number is already recorded for this license type.')]);
            }

            $license->fill([
                'license_number' => $data['license_number'],
                'issued_on' => $data['issued_on'],
                'expires_on' => $data['expires_on'] ?? null,
            ]);
            if ($license->exists && ! $license->isDirty()) {
                return $license;
            }

            $created = ! $license->exists;
            $this->write($license);
            $this->audit->record('clinic.license_'.($created ? 'created' : 'updated'), 'clinic_license', $license->id, $actor, clinicId: $clinic->id);

            return $license;
        });
    }

    /** Move a pending license to verified or rejected. Both are final. */
    public function decide(User $actor, Clinic $clinic, int $id, Status $decision): ClinicLicense
    {
        Gate::forUser($actor)->authorize(Permission::VERIFY_CLINIC_LICENSES);

        return DB::transaction(function () use ($actor, $clinic, $id, $decision): ClinicLicense {
            $clinic = $this->openClinic($clinic);
            $license = $clinic->licenses()->lockForUpdate()->findOrFail($id);
            if ($decision === Status::Pending) {
                throw ValidationException::withMessages(['verification_status' => __('Invalid license decision.')]);
            }
            $this->requirePending($license);
            if ($decision === Status::Verified && $license->expires_on !== null && $license->expires_on->isBefore(today())) {
                throw ValidationException::withMessages(['verification_status' => __('An expired license cannot be verified.')]);
            }

            $license->verification_status = $decision;
            $this->write($license);
            $this->audit->record('clinic.license_'.$decision->value, 'clinic_license', $license->id, $actor, clinicId: $clinic->id);

            return $license;
        });
    }

    private function openClinic(Clinic $clinic): Clinic
    {
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
        }

        return $clinic;
    }

    private function requirePending(ClinicLicense $license): void
    {
        if ($license->verification_status !== Status::Pending) {
            throw ValidationException::withMessages(['verification_status' => __('Only a pending license can be changed.')]);
        }
    }

    private function write(ClinicLicense $license): void
    {
        if (! $license->save()) {
            throw new RuntimeException('The clinic license write was cancelled.');
        }
    }
}
