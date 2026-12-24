<?php

namespace Database\Factories\Branches;

use App\Models\Branches\BranchAddress;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BranchAddress> */
final class BranchAddressFactory extends Factory
{
    public function definition(): array
    {
        return [
            'address_type' => 'operating',
            'city_or_locality' => fake()->city(),
            'district_or_neighborhood' => null,
            'street_address' => fake()->streetAddress(),
            'building_name' => null,
            'postal_code' => null,
            'landmark' => null,
            'directions' => null,
            'latitude' => null,
            'longitude' => null,
            'is_primary' => false,
        ];
    }

    public function forBranch(int $clinicId, int $branchId): static
    {
        return $this->state(['clinic_id' => $clinicId, 'branch_id' => $branchId]);
    }

    public function inAdministrativeArea(int $areaId): static
    {
        return $this->state(['administrative_area_id' => $areaId]);
    }
}
