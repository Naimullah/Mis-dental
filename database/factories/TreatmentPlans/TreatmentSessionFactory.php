<?php

namespace Database\Factories\TreatmentPlans;

use App\Models\TreatmentPlans\TreatmentSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic treatment sessions only. Identity is guarded, so pass `clinic_id`, `branch_id`, `patient_id`, `dentist_id`
 * and `created_by` (and optionally `plan_id`, `appointment_id`, `room_id`) through `state`. A new session is always planned
 * and gets its first history event; `moved` follows the allowed path to a later state, sets the times and signature the
 * state needs and records each event, as the service does. The notes are plainly synthetic.
 *
 * @extends Factory<TreatmentSession>
 */
class TreatmentSessionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'status' => 'planned',
            'clinical_notes' => 'Demo session note (fictional).',
            'created_at' => '2026-12-19 04:00:00',
            'updated_at' => '2026-12-19 04:00:00',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (TreatmentSession $session): void {
            $this->event($session, null, 'planned', (int) $session->created_by, '2026-12-19 04:00:00');
        });
    }

    /** @param  list<string>  $path  later states in order, for example ['in_progress', 'completed', 'signed'] */
    public function moved(array $path, int $userId): static
    {
        return $this->afterCreating(function (TreatmentSession $session) use ($path, $userId): void {
            $from = 'planned';
            $time = ['in_progress' => '2026-12-19 05:00:00', 'completed' => '2026-12-19 06:00:00', 'signed' => '2026-12-19 07:00:00', 'cancelled' => '2026-12-19 05:30:00'];
            foreach ($path as $to) {
                $changes = ['status' => $to, 'updated_at' => $time[$to]];
                if ($to === 'in_progress') {
                    $changes['started_at'] = $time[$to];
                } elseif ($to === 'completed') {
                    $changes['completed_at'] = $time[$to];
                } elseif ($to === 'signed') {
                    $changes += ['signed_at' => $time[$to], 'signed_by' => $userId];
                }
                $session->forceFill($changes)->save();
                $this->event($session, $from, $to, $userId, $time[$to]);
                $from = $to;
            }
        });
    }

    private function event(TreatmentSession $session, ?string $from, string $to, int $actor, string $at): void
    {
        DB::table('treatment_session_events')->insert(['clinic_id' => $session->clinic_id, 'session_id' => $session->getKey(),
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => $at]);
    }
}
