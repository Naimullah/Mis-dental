<?php

namespace App\Services\Clinics;

use App\Concerns\LegalEntityTaxRegistrationRules;
use App\Enums\ClinicLegalEntityStatus;
use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\LegalEntities\LegalEntityTaxRegistration;
use App\Models\Users\User;
use App\Policies\LegalEntityTaxRegistrationPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class LegalEntityTaxRegistrationService
{
    use LegalEntityTaxRegistrationRules;

    public function __construct(private readonly AuditTrail $audit, private readonly LegalEntityTaxRegistrationPolicy $policy) {}

    public function create(User $actor, Clinic $clinic, int $entityId, #[\SensitiveParameter] array $data): void
    {
        DB::transaction(function () use ($actor, $clinic, $entityId, $data): void {
            $this->policy->authorize($actor, $clinic, 'create');
            $data = Validator::make($this->normalizeRegistration($data),
                $this->registrationRules())->validate();
            $entity = $this->lockEligibleEntity($clinic, $entityId);
            $to = $data['valid_until'] ?? null;
            $overlaps = $entity->taxRegistrations()->where('clinic_id', $clinic->id)->where('tax_type', $data['tax_type'])
                ->when($to !== null, fn ($query) => $query->where('valid_from', '<=', $to))
                ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $data['valid_from']))
                ->exists();
            if ($overlaps) {
                throw ValidationException::withMessages(['valid_from' => __('Dates overlap another registration of this tax type.')]);
            }

            $record = $entity->taxRegistrations()->make();
            $record->clinic_id = $clinic->id;
            $record->tax_type = $data['tax_type'];
            $record->tax_number_encrypted = $data['tax_number'];
            $record->valid_from = $data['valid_from'];
            $record->valid_until = $to;
            $this->write($actor, $record, 'created');
        });
    }

    public function close(User $actor, Clinic $clinic, int $entityId, int $id, string $date): void
    {
        DB::transaction(function () use ($actor, $clinic, $entityId, $id, $date): void {
            $this->policy->authorize($actor, $clinic, 'update');
            Validator::make(['valid_until' => $date], ['valid_until' => ['required', 'date_format:Y-m-d']])->validate();
            $entity = $this->lockEligibleEntity($clinic, $entityId);
            $record = $entity->taxRegistrations()->where('clinic_id', $clinic->id)
                ->select(['id', 'clinic_id', 'legal_entity_id', 'valid_from', 'valid_until'])->lockForUpdate()->findOrFail($id);
            if ($record->valid_until === $date) {
                return;
            }
            if ($record->valid_until !== null) {
                throw ValidationException::withMessages(['valid_until' => __('This registration already has an end date.')]);
            }
            if ($date < $record->valid_from) {
                throw ValidationException::withMessages(['valid_until' => __('The end date must be on or after the start date.')]);
            }

            $record->valid_until = $date;
            $this->write($actor, $record, 'closed');
        });
    }

    private function lockEligibleEntity(Clinic $clinic, int $entityId): ClinicLegalEntity
    {
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        $entity = $clinic->legalEntities()->select(['id', 'clinic_id', 'registration_status'])->lockForUpdate()->findOrFail($entityId);

        if ($clinic->status !== ClinicStatus::Active || $entity->registration_status !== ClinicLegalEntityStatus::Registered) {
            throw ValidationException::withMessages(['legal_entity' => __('Choose a registered legal entity in an open clinic.')]);
        }

        return $entity;
    }

    private function write(User $actor, LegalEntityTaxRegistration $record, string $action): void
    {
        try {
            if (! $record->save()) {
                throw new RuntimeException('The tax registration write was cancelled.');
            }
        } catch (QueryException) {
            // SQL exception messages include bound ciphertext. Never pass the original exception to logs.
            throw new RuntimeException('Unable to save the tax registration.');
        }

        $this->audit->record('clinic.tax_registration_'.$action, 'legal_entity_tax_registration', $record->id, $actor, clinicId: $record->clinic_id);
    }
}
