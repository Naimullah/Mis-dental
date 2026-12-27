<?php

namespace Database\Factories\Laboratory;

use App\Models\Laboratory\LaboratoryCase;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LaboratoryCase> */
final class LaboratoryCaseFactory extends Factory
{
    protected $model = LaboratoryCase::class;

    /**
     * Synthetic cases only. Pass clinic_id, branch_id, patient_id, dentist_id and laboratory_id of one clinic.
     * A new case is always ordered; `moved` follows the allowed path to a later state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'case_no' => fake()->unique()->numerify('LC-######'),
            'work_type' => 'Synthetic crown',
            'status' => 'ordered',
            'created_at' => now()->utc()->format('Y-m-d H:i:s'),
        ];
    }

    /** @param list<string> $path later states in order, for example ['sent', 'received'] */
    public function moved(array $path): static
    {
        return $this->afterCreating(function (LaboratoryCase $case) use ($path): void {
            foreach ($path as $to) {
                $stamp = now()->utc()->format('Y-m-d H:i:s');
                $case->forceFill(['status' => $to] + match ($to) {
                    'sent' => ['sent_at' => $stamp],
                    'received' => ['received_at' => $stamp],
                    default => [],
                })->save();
            }
        });
    }
}
