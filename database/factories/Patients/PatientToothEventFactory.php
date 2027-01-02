<?php

namespace Database\Factories\Patients;

use App\Models\Examinations\Examination;
use App\Models\Patients\PatientToothEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientToothEvent> */
final class PatientToothEventFactory extends Factory
{
    public function definition(): array
    {
        return ['tooth_id' => null, 'procedure_id' => null];
    }

    public function forExamination(Examination $exam, string $code, ?int $tooth = null): static
    {
        return $this->state([
            'clinic_id' => $exam->getAttribute('clinic_id'),
            'patient_id' => $exam->getAttribute('patient_id'),
            'branch_id' => $exam->getAttribute('branch_id'),
            'recorded_by' => $exam->getAttribute('signed_by'),
            'examination_id' => $exam->getKey(),
            'event_type' => 'examination',
            'tooth_id' => $tooth,
            'tooth_status_code' => $code,
            'occurred_at' => $exam->getRawOriginal('examined_at'),
        ]);
    }
}
