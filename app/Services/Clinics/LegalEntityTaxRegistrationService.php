<?php

namespace App\Services\Clinics;

use App\Enums\ClinicLegalEntityStatus;
use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\LegalEntities\LegalEntityTaxRegistration;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class LegalEntityTaxRegistrationService
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function create(User $actor, Clinic $clinic, ClinicLegalEntity $entity, array $data): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS);

        DB::transaction(function () use ($actor, $clinic, $entity, $data): void {
            $entity = $this->lockEligibleEntity($clinic, $entity);
            $to = $data['valid_until'] ?? null;
            $overlaps = $entity->taxRegistrations()->where('tax_type', $data['tax_type'])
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

    public function close(User $actor, Clinic $clinic, ClinicLegalEntity $entity, int $id, string $date): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS);

        DB::transaction(function () use ($actor, $clinic, $entity, $id, $date): void {
            $entity = $this->lockEligibleEntity($clinic, $entity);
            $record = $entity->taxRegistrations()->lockForUpdate()->findOrFail($id);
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

    private function lockEligibleEntity(Clinic $clinic, ClinicLegalEntity $entity): ClinicLegalEntity
    {
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        $entity = $clinic->legalEntities()->lockForUpdate()->findOrFail($entity->id);

        if ($clinic->status === ClinicStatus::Closed || $entity->registration_status !== ClinicLegalEntityStatus::Registered) {
            throw ValidationException::withMessages(['legal_entity' => __('Choose a registered legal entity in an open clinic.')]);
        }

        return $entity;
    }

    private function write(User $actor, LegalEntityTaxRegistration $record, string $action): void
    {
        if (! $record->save()) {
            throw new RuntimeException('The tax registration write was cancelled.');
        }

        $this->audit->record('clinic.tax_registration_'.$action, 'legal_entity_tax_registration', $record->id, $actor, clinicId: $record->clinic_id);
    }
}
