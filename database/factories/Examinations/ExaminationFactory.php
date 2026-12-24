<?php

namespace Database\Factories\Examinations;

use App\Models\Examinations\Examination;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic examinations only, with plainly fake text. Needs an existing clinic, branch, patient, dentist and user:
 * pass `clinic_id`, `branch_id`, `patient_id`, `dentist_id` and `created_by` (or use `forBranch`). Identity and status
 * are guarded attributes, so they are set through `state`. A new examination is always a draft; `signed` and `amended`
 * move it along the allowed path and keep the same note versions the service keeps.
 *
 * @extends Factory<Examination>
 */
class ExaminationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'chief_complaint' => 'Synthetic complaint '.fake()->unique()->numberBetween(1, 999999),
            'clinical_notes' => 'Synthetic clinical note '.fake()->unique()->numberBetween(1, 999999),
            'examined_at' => '2026-12-19 04:00:00',
            'status' => 'draft',
            'authored_locale_code' => null,
            'appointment_id' => null,
        ];
    }

    public function forBranch(int $clinicId, int $branchId): static
    {
        return $this->state(['clinic_id' => $clinicId, 'branch_id' => $branchId]);
    }

    /** Signs the draft after creation as the given user, keeping note version 1. */
    public function signed(int $userId): static
    {
        return $this->afterCreating(function (Examination $examination) use ($userId): void {
            $this->sign($examination, $userId);
        });
    }

    /** Signs, then amends once (note version 2) as the given user. */
    public function amended(int $userId): static
    {
        return $this->afterCreating(function (Examination $examination) use ($userId): void {
            $this->sign($examination, $userId);
            $examination->forceFill(['status' => 'amended', 'chief_complaint' => 'Amended '.$examination->chief_complaint, 'updated_at' => now()->format('Y-m-d H:i:s')])->save();
            $this->version($examination, 2, 'amended', $userId);
        });
    }

    private function sign(Examination $examination, int $userId): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $examination->forceFill(['status' => 'signed', 'signed_at' => $now, 'signed_by' => $userId, 'updated_at' => $now])->save();
        $this->version($examination, 1, 'signed', $userId);
    }

    private function version(Examination $examination, int $number, string $status, int $userId): void
    {
        DB::table('examination_note_versions')->insert([
            'clinic_id' => $examination->clinic_id, 'examination_id' => $examination->getKey(), 'version_no' => $number, 'status' => $status,
            'dentist_id' => $examination->dentist_id, 'chief_complaint' => $examination->chief_complaint, 'clinical_notes' => $examination->clinical_notes,
            'examined_at' => $examination->examined_at->format('Y-m-d H:i:s'), 'authored_locale_code' => $examination->authored_locale_code,
            'saved_by' => $userId, 'saved_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }
}
