<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicLegalEntityStatus as Status;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ClinicLegalEntityService
{
    /** Entity fields whose before and after values are audited. The tax identifier is never among them. */
    private const AUDITED = ['country_code', 'legal_name', 'registration_number', 'registered_at', 'registration_status'];

    public function __construct(private readonly AuditTrail $audit) {}

    /** @param array<string, mixed> $data */
    public function save(User $actor, Clinic $clinic, ?int $id, array $data): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_LEGAL_ENTITIES);

        DB::transaction(function () use ($actor, $clinic, $id, $data): void {
            $clinic = $this->openClinic($clinic);
            $entity = $id === null ? $clinic->legalEntities()->make() : $this->lockEntity($clinic, $id);
            $this->requireStatus($entity, Status::Draft);
            $before = $this->values($entity);
            $hadTax = $entity->tax_identifier_encrypted !== null;
            $entity->fill($data);
            $taxChange = null;
            if (array_key_exists('tax_identifier', $data)) {
                $taxChange = match (true) {
                    $data['tax_identifier'] === $entity->tax_identifier_encrypted => null,
                    $data['tax_identifier'] === null => ['on_file', 'cleared'],
                    $hadTax => ['on_file', 'changed'],
                    default => ['none', 'set'],
                };
                $entity->tax_identifier_encrypted = $data['tax_identifier'];
            }

            if ($entity->exists && ! $entity->isDirty()) {
                return;
            }

            $this->write($actor, $entity, $id === null ? 'created' : 'updated', $before, $taxChange);
        });
    }

    public function transition(User $actor, Clinic $clinic, int $id, Status $next): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_LEGAL_ENTITIES);

        DB::transaction(function () use ($actor, $clinic, $id, $next): void {
            $clinic = $this->openClinic($clinic);
            $entity = $this->lockEntity($clinic, $id);
            if ($entity->registration_status === $next) {
                return;
            }

            match ($next) {
                Status::Registered => $this->requireStatus($entity, Status::Draft),
                Status::Retired => $this->requireStatus($entity, Status::Registered),
                Status::Draft => throw ValidationException::withMessages(['registration_status' => __('Invalid legal entity status change.')]),
            };

            if ($next === Status::Registered && ($entity->registration_number === null || $entity->registered_at === null)) {
                throw ValidationException::withMessages([
                    'registration_status' => __('Enter a registration number and date before registering this legal entity.'),
                ]);
            }

            if ($next === Status::Retired && $entity->taxRegistrations()
                ->where(fn ($query) => $query->whereNull('valid_until')->orWhereRaw('valid_until >= CURRENT_DATE'))
                ->exists()) {
                throw ValidationException::withMessages([
                    'registration_status' => __('End effective or scheduled tax registrations before retiring this legal entity.'),
                ]);
            }
            if ($next === Status::Retired && ClinicBranch::query()
                ->where('clinic_id', $clinic->id)->where('legal_entity_id', $entity->id)
                ->where('status', BranchStatus::Active->value)->exists()) {
                throw ValidationException::withMessages([
                    'registration_status' => __('Reassign or suspend active branches before retiring this legal entity.'),
                ]);
            }

            $before = $this->values($entity);
            $entity->registration_status = $next;
            $this->write($actor, $entity, $next->value, $before);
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

    private function lockEntity(Clinic $clinic, int $id): ClinicLegalEntity
    {
        return $clinic->legalEntities()->lockForUpdate()->findOrFail($id);
    }

    private function requireStatus(ClinicLegalEntity $entity, Status $status): void
    {
        if ($entity->registration_status !== $status) {
            throw ValidationException::withMessages(['registration_status' => __('Invalid legal entity status change.')]);
        }
    }

    /**
     * @param  array<string, string|null>  $before
     * @param  array{0: string, 1: string}|null  $taxChange  only the state of the tax identifier, never its value
     */
    private function write(User $actor, ClinicLegalEntity $entity, string $action, array $before = [], ?array $taxChange = null): void
    {
        if (! $entity->save()) {
            throw new RuntimeException('The legal entity write was cancelled.');
        }

        $event = $this->audit->record('clinic.legal_entity_'.$action, 'clinic_legal_entity', $entity->id, $actor, clinicId: $entity->clinic_id);
        $changes = [];
        foreach ($this->values($entity) as $field => $value) {
            $changes[$field] = [$before[$field] ?? null, $value];
        }
        if ($taxChange !== null) {
            $changes['tax_identifier'] = $taxChange;
        }
        $this->audit->recordChanges($event, $changes);
    }

    /** @return array<string, string|null> */
    private function values(ClinicLegalEntity $entity): array
    {
        if (! $entity->exists) {
            return array_fill_keys(self::AUDITED, null);
        }

        $values = [];
        foreach (self::AUDITED as $field) {
            $value = $entity->getAttribute($field);
            $values[$field] = match (true) {
                $value === null => null,
                $value instanceof Status => $value->value,
                $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
                default => (string) $value,
            };
        }

        return $values;
    }
}
