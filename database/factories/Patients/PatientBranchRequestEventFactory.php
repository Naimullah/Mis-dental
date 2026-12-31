<?php

namespace Database\Factories\Patients;

use App\Models\Patients\PatientBranchRequest;
use App\Models\Patients\PatientBranchRequestEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientBranchRequestEvent> */
final class PatientBranchRequestEventFactory extends Factory
{
    /** For isolated test drafts created directly by the parent factory. */
    public function forDraft(PatientBranchRequest $request): static
    {
        return $this->state([
            'clinic_id' => $request->clinic_id,
            'request_id' => $request->id,
            'actor_user_id' => $request->requested_by,
        ]);
    }

    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'from_status' => null,
            'to_status' => 'draft',
            'event_type' => 'created',
            'occurred_at' => now()->utc()->toDateTimeString(),
        ];
    }
}
