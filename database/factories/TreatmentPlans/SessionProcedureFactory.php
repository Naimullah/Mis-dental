<?php

namespace Database\Factories\TreatmentPlans;

use App\Models\TreatmentPlans\SessionProcedure;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic session procedures only. Identity is guarded, so pass `clinic_id`, `session_id`, `clinic_service_id` and
 * `created_by` (and optionally `plan_item_id`) through `state`. The session must be planned or in progress when the
 * procedure is made. A new procedure is always planned and gets its first history event; `moved` follows the allowed
 * path to a later state, sets the performed time and signature the state needs and records each event, as the service
 * does (`entered_in_error` needs the reason). The notes are plainly synthetic.
 *
 * @extends Factory<SessionProcedure>
 */
class SessionProcedureFactory extends Factory
{
    public function definition(): array
    {
        return [
            'actual_fee' => '1500.0000',
            'currency_code' => 'AFN',
            'performed_at' => '2026-12-19 04:00:00',
            'status' => 'planned',
            'notes' => 'Demo procedure note (fictional).',
            'created_at' => '2026-12-19 04:00:00',
            'updated_at' => '2026-12-19 04:00:00',
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (SessionProcedure $procedure): void {
            $this->event($procedure, null, 'planned', (int) $procedure->created_by, '2026-12-19 04:00:00');
        });
    }

    /** @param  list<string>  $path  later states in order, for example ['performed', 'signed'] */
    public function moved(array $path, int $userId): static
    {
        return $this->afterCreating(function (SessionProcedure $procedure) use ($path, $userId): void {
            $from = 'planned';
            $time = ['performed' => '2026-12-19 05:10:00', 'signed' => '2026-12-19 05:20:00', 'entered_in_error' => '2026-12-19 05:30:00'];
            foreach ($path as $to) {
                $changes = ['status' => $to, 'updated_at' => $time[$to]];
                if ($to === 'performed') {
                    $changes['performed_at'] = $time[$to];
                } elseif ($to === 'signed') {
                    $changes += ['signed_at' => $time[$to], 'signed_by' => $userId];
                }
                $procedure->forceFill($changes)->save();
                $this->event($procedure, $from, $to, $userId, $time[$to], $to === 'entered_in_error' ? 'Entered in error (fictional).' : null);
                $from = $to;
            }
        });
    }

    private function event(SessionProcedure $procedure, ?string $from, string $to, int $actor, string $at, ?string $reason = null): void
    {
        DB::table('session_procedure_events')->insert(['clinic_id' => $procedure->clinic_id, 'procedure_id' => $procedure->getKey(),
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => $at, 'reason' => $reason]);
    }
}
