<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicAddress;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ClinicAddressService
{
    public function __construct(private readonly AuditTrail $audit) {}

    /**
     * Create (when $id is null) or edit one address of an open clinic. Audited without address text.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(User $actor, Clinic $clinic, ?int $id, array $data): ClinicAddress
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_CLINIC_ADDRESSES);

        return DB::transaction(function () use ($actor, $clinic, $id, $data): ClinicAddress {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
            }

            $this->checkArea($data['country_code'], $data['administrative_area_id'] ?? null);

            /** @var ClinicAddress $address */
            $address = $id === null ? $clinic->addresses()->make() : $clinic->addresses()->lockForUpdate()->findOrFail($id);
            $taken = $clinic->addresses()->where('address_type', $data['address_type'])
                ->when($address->exists, fn ($query) => $query->whereKeyNot($address->id))->exists();
            if ($taken) {
                throw ValidationException::withMessages(['address_type' => __('This clinic already has an address of this type.')]);
            }

            $address->fill($data);
            if ($address->exists && ! $address->isDirty()) {
                return $address;
            }

            $created = ! $address->exists;
            if (! $address->save()) {
                throw new RuntimeException('The clinic address write was cancelled.');
            }
            $this->audit->record('clinic.address_'.($created ? 'created' : 'updated'), 'clinic_address', $address->id, $actor, clinicId: $clinic->id);

            return $address;
        });
    }

    private function checkArea(string $country, mixed $areaId): void
    {
        if ($areaId === null) {
            return;
        }

        $area = AdministrativeArea::query()->whereKey($areaId)->lockForUpdate()->first();
        if ($area === null || $area->country_code !== $country || ! $area->is_active) {
            throw ValidationException::withMessages([
                'administrative_area_id' => __('Choose an active area in the selected country.'),
            ]);
        }
    }
}
