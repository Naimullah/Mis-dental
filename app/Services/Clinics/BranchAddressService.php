<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Http\Requests\SaveBranchAddressRequest;
use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Models\Branches\BranchAddress;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use App\Support\SafeText;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * T02.02 — Branch Addresses.
 *
 * Creates and updates physical operating addresses.
 *
 * Clinic and branch identity cannot be changed.
 * Country is inherited from the clinic branch.
 *
 * No delete operation is provided.
 */
final class BranchAddressService
{
    public function __construct(
        private readonly AuditTrail $audit
    ) {}

    /**
     * Create an address for a clinic branch.
     *
     * @param  array<string, mixed>  $input
     */
    public function create(
        User $actor,
        int $clinicId,
        int $branchId,
        array $input
    ): BranchAddress {
        return $this->save(
            $actor,
            $clinicId,
            $branchId,
            null,
            $input
        );
    }

    /**
     * Update an existing branch address.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(
        User $actor,
        int $clinicId,
        int $branchId,
        int $addressId,
        array $input
    ): BranchAddress {
        return $this->save(
            $actor,
            $clinicId,
            $branchId,
            $addressId,
            $input
        );
    }

    /**
     * Shared transactional create/update workflow.
     *
     * @param  array<string, mixed>  $input
     */
    private function save(
        User $actor,
        int $clinicId,
        int $branchId,
        ?int $addressId,
        array $input
    ): BranchAddress {
        abort_unless($actor->exists && $actor->is_active, 403);

        // 3. Normalize and validate input.
        $input = $this->normalize($input);

        $request = new SaveBranchAddressRequest;
        $rules = $request->rules();

        // Reject unknown attributes rather than
        // silently accepting or ignoring them.
        foreach (array_keys($input) as $field) {
            if (! array_key_exists($field, $rules)) {
                throw ValidationException::withMessages([
                    $field => __(
                        'This field is not permitted.'
                    ),
                ]);
            }
        }

        $data = Validator::make(
            $input,
            $rules,
            $request->messages(),
            $request->attributes(),
        )->validate();
        // PUT replaces address details. Omitted optional fields are cleared.
        $data += array_fill_keys([
            'district_or_neighborhood',
            'building_name', 'postal_code', 'landmark', 'directions', 'latitude', 'longitude',
        ], null);
        $data['is_primary'] = (bool) ($data['is_primary'] ?? false);

        try {
            // 4. Every change is transactional.
            return DB::transaction(function () use (
                $actor,
                $clinicId,
                $branchId,
                $addressId,
                $data
            ): BranchAddress {
                // Lock order:
                // clinic -> branch -> address.
                $clinic = Clinic::query()
                    ->lockForUpdate()
                    ->findOrFail($clinicId);

                if ($clinic->status === ClinicStatus::Closed) {
                    throw ValidationException::withMessages([
                        'status' => __(
                            'A closed clinic cannot be changed.'
                        ),
                    ]);
                }

                // Scope branch lookup to its clinic.
                $branch = ClinicBranch::query()
                    ->where('clinic_id', $clinicId)
                    ->lockForUpdate()
                    ->findOrFail($branchId);

                $this->authorize($actor, $branch);

                if ($branch->status === BranchStatus::Closed) {
                    throw ValidationException::withMessages([
                        'status' => __(
                            'A closed branch cannot be changed.'
                        ),
                    ]);
                }

                // Physical addresses require an
                // established branch country.
                if ($branch->country_iso2 === null) {
                    throw ValidationException::withMessages([
                        'branch_id' => __(
                            'Configure the branch country first.'
                        ),
                    ]);
                }

                // 5. Validate administrative area
                // against the inherited country.
                $area = AdministrativeArea::query()
                    ->lockForUpdate()
                    ->find($data['administrative_area_id']);

                if (
                    $area === null
                    || ! $area->is_active
                    || $area->country_code !== $branch->country_iso2
                ) {
                    throw ValidationException::withMessages([
                        'administrative_area_id' => __(
                            'Choose an active administrative area in the branch country.'
                        ),
                    ]);
                }

                // 6. Create or find an address
                // within this exact clinic and branch.
                if ($addressId === null) {
                    $address = new BranchAddress;

                    $address->clinic_id = $clinicId;
                    $address->branch_id = $branchId;
                } else {
                    $address = BranchAddress::query()
                        ->where('clinic_id', $clinicId)
                        ->where('branch_id', $branchId)
                        ->lockForUpdate()
                        ->findOrFail($addressId);
                }

                $created = ! $address->exists;

                // 8. Promote the selected address.
                // Demote the previous primary first,
                // avoiding partial unique-index errors.
                if (
                    $data['is_primary']
                    && (
                        $created
                        || ! $address->is_primary
                    )
                ) {
                    $previous = BranchAddress::query()
                        ->where('clinic_id', $clinicId)
                        ->where('branch_id', $branchId)
                        ->where('is_primary', true)
                        ->when(
                            ! $created,
                            fn ($query) => $query->whereKeyNot($address->id)
                        )
                        ->lockForUpdate()
                        ->first();
                    if ($previous !== null) {
                        $previous->is_primary = false;
                        if (! $previous->save()) {
                            throw new RuntimeException('The previous primary address write was cancelled.');
                        }
                        $this->audit->record('branch.address_primary_changed', 'branch_address', $previous->id, $actor, clinicId: $clinicId);
                    }
                }

                // 9. Fill only approved attributes.
                $address->fill($data);

                // No-op updates do not create
                // unnecessary audit records.
                if (
                    ! $created
                    && ! $address->isDirty()
                ) {
                    return $address;
                }

                if (! $address->save()) {
                    throw new RuntimeException(
                        'The branch address write was cancelled.'
                    );
                }

                // 10. Record the security event
                // in the same transaction.
                // Do not store address text in audit.
                $action = $created
                    ? 'branch.address_created'
                    : 'branch.address_updated';

                $this->audit->record(
                    $action,
                    'branch_address',
                    $address->id,
                    $actor,
                    clinicId: $clinicId
                );

                return $address;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent operation may attempt
            // to create another primary address.
            if (
                filter_var(
                    $input['is_primary'] ?? false,
                    FILTER_VALIDATE_BOOLEAN
                )
            ) {
                throw ValidationException::withMessages([
                    'is_primary' => __(
                        'This branch already has a primary address. Please retry.'
                    ),
                ]);
            }

            throw $e;
        }
    }

    public function delete(User $actor, int $clinicId, int $branchId, int $addressId): void
    {
        DB::transaction(function () use ($actor, $clinicId, $branchId, $addressId): void {
            [$clinic, $branch] = $this->lockOwner($clinicId, $branchId);
            $this->authorize($actor, $branch);
            $address = BranchAddress::query()->where('clinic_id', $clinic->id)
                ->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($addressId);
            if (! $address->delete()) {
                throw new RuntimeException('The branch address removal was cancelled.');
            }
            $this->audit->record('branch.address_deleted', 'branch_address', $address->id, $actor, clinicId: $clinic->id);
        }, 3);
    }

    public function restore(User $actor, int $clinicId, int $branchId, int $addressId): void
    {
        DB::transaction(function () use ($actor, $clinicId, $branchId, $addressId): void {
            [$clinic, $branch] = $this->lockOwner($clinicId, $branchId);
            $this->authorize($actor, $branch);
            $address = BranchAddress::withTrashed()->where('clinic_id', $clinic->id)
                ->where('branch_id', $branch->id)->whereNotNull('deleted_at')->lockForUpdate()->findOrFail($addressId);
            $area = AdministrativeArea::query()->lockForUpdate()->find($address->administrative_area_id);
            if ($area === null || ! $area->is_active || $area->country_code !== $branch->country_iso2) {
                throw ValidationException::withMessages(['administrative_area_id' => __('The address cannot be restored because its administrative area is unavailable or no longer matches the branch country.')]);
            }
            if ($address->is_primary && BranchAddress::query()->where('branch_id', $branch->id)->where('is_primary', true)->exists()) {
                throw ValidationException::withMessages(['is_primary' => __('Another active address is already primary for this branch.')]);
            }
            if (! $address->restore()) {
                throw new RuntimeException('The branch address restore was cancelled.');
            }
            $this->audit->record('branch.address_restored', 'branch_address', $address->id, $actor, clinicId: $clinic->id);
        }, 3);
    }

    /** @return array{Clinic, ClinicBranch} */
    private function lockOwner(int $clinicId, int $branchId): array
    {
        $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinicId);
        if ($clinic->status === ClinicStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed clinic cannot be changed.')]);
        }
        $branch = ClinicBranch::query()->where('clinic_id', $clinicId)->lockForUpdate()->findOrFail($branchId);
        if ($branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['status' => __('A closed branch cannot be changed.')]);
        }

        return [$clinic, $branch];
    }

    private function authorize(User $actor, ClinicBranch $branch): void
    {
        if ($actor->scope === 'platform') {
            Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_ADDRESSES);

            return;
        }

        abort_unless(in_array(
            Permission::MANAGE_BRANCH_ADDRESSES_SCOPED,
            app(BranchMembershipAccess::class)->permissions($actor, $branch),
            true,
        ), 403);
    }

    /**
     * Normalize text consistently for service calls.
     *
     * Empty optional text becomes NULL.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalize(array $input): array
    {
        $fields = [
            'address_type',
            'city_or_locality',
            'district_or_neighborhood',
            'street_address',
            'building_name',
            'postal_code',
            'landmark',
            'directions',
        ];

        foreach ($fields as $field) {
            if (
                ! array_key_exists($field, $input)
                || ! is_string($input[$field])
            ) {
                continue;
            }

            $value = SafeText::normalize(str_replace(["\r\n", "\r"], "\n", $input[$field]));

            $input[$field] = $value === ''
                ? null
                : $value;
        }

        return $input;
    }
}
