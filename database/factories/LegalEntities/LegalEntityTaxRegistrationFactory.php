<?php

namespace Database\Factories\LegalEntities;

use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\LegalEntities\LegalEntityTaxRegistration;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LegalEntityTaxRegistration> */
final class LegalEntityTaxRegistrationFactory extends Factory
{
    /** Supply a registered parent with forEntity() or both tenant keys explicitly. */
    public function definition(): array
    {
        return [
            'tax_type' => 'demo_'.fake()->unique()->numerify('########'),
            'tax_number_encrypted' => 'SYNTHETIC-'.fake()->uuid(),
            'valid_from' => '2020-01-01',
            'valid_until' => null,
        ];
    }

    public function forEntity(ClinicLegalEntity $entity): static
    {
        return $this->state(['clinic_id' => $entity->clinic_id, 'legal_entity_id' => $entity->id]);
    }
}
