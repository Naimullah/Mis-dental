<?php

namespace Database\Factories\Diagnoses;

use App\Models\Diagnoses\Diagnosis;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic diagnoses only, with plainly fake text. Identity is guarded, so pass `clinic_id`, `branch_id`, `patient_id`,
 * `dentist_id`, `diagnosis_code` and `created_by` through `state`. A new diagnosis is always provisional and gets its
 * first history event; `moved` follows the allowed path to a later state and records each event, as the service does.
 *
 * @extends Factory<Diagnosis>
 */
class DiagnosisFactory extends Factory
{
    public function definition(): array
    {
        return [
            'examination_id' => null,
            'tooth_id' => null,
            'diagnosis_text' => 'Synthetic diagnosis '.fake()->unique()->numberBetween(1, 999999),
            'status' => 'provisional',
            'authored_locale_code' => null,
            'created_at' => '2026-12-19 04:00:00',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Diagnosis $diagnosis): void {
            $this->event($diagnosis, null, 'provisional', (int) $diagnosis->created_by);
        });
    }

    /** @param  list<string>  $path  later states in order, for example ['confirmed', 'resolved'] */
    public function moved(array $path, int $userId): static
    {
        return $this->afterCreating(function (Diagnosis $diagnosis) use ($path, $userId): void {
            $from = 'provisional';
            foreach ($path as $to) {
                $diagnosis->forceFill(['status' => $to, 'updated_at' => now()->format('Y-m-d H:i:s')])->save();
                $this->event($diagnosis, $from, $to, $userId);
                $from = $to;
            }
        });
    }

    private function event(Diagnosis $diagnosis, ?string $from, string $to, int $actor): void
    {
        DB::table('diagnosis_events')->insert(['clinic_id' => $diagnosis->clinic_id, 'diagnosis_id' => $diagnosis->getKey(),
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => now()->format('Y-m-d H:i:s')]);
    }
}
