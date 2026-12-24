<?php

namespace Database\Seeders\TreatmentPlans;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: three fictional treatment sessions (one planned, one in progress, one signed) at the main branch of
 * each demo clinic, for the demo dentist and the demo patient PT-000001. They link to the demo plan TP-DEMO-I2 when it is
 * in progress (run it after DemoTreatmentPlanItemSeeder) and otherwise stand alone; no appointment or room is linked. All
 * notes are plainly synthetic ("Demo session note ..."). Local/testing only; idempotent by clinic, patient and note text;
 * each step also writes its state-history event and a signed console audit without any clinical text; the whole batch
 * rolls back if audit storage fails. The demo user stands in for the dentist as actor: the service (not this seeder)
 * enforces that only the session's dentist starts, completes and signs.
 * Run with: php artisan db:seed --class="Database\Seeders\TreatmentPlans\DemoTreatmentSessionSeeder"
 */
class DemoTreatmentSessionSeeder extends Seeder
{
    /** [note, path of states after planned] */
    private const SESSIONS = [
        ['Demo session note planned (fictional).', []],
        ['Demo session note in progress (fictional).', ['in_progress']],
        ['Demo session note signed (fictional).', ['in_progress', 'completed', 'signed']],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo treatment sessions may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('treatment_sessions')) {
            return;
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo treatment sessions were skipped.');

            return;
        }

        DB::transaction(function () use ($audit, $actor): void {
            $branches = DB::table('clinic_branches')
                ->join('clinics', 'clinics.id', '=', 'clinic_branches.clinic_id')
                ->whereIn('clinics.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where('clinic_branches.is_main_branch', 1)->where('clinic_branches.status', '!=', 'closed')
                ->orderBy('clinic_branches.id')
                ->get(['clinic_branches.id as branch_id', 'clinic_branches.clinic_id']);

            foreach ($branches as $branch) {
                $clinicId = (int) $branch->clinic_id;
                $dentist = DB::table('dentists')->where('clinic_id', $clinicId)
                    ->where('professional_registration_no', 'DEMO-DENT-'.$clinicId)->where('professional_status', 'active')->value('id');
                $patient = DB::table('patients')->where(['clinic_id' => $clinicId, 'patient_no' => 'PT-000001'])->value('id');
                if ($dentist === null || $patient === null) {
                    continue;
                }
                $plan = DB::table('treatment_plans')->where(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id, 'patient_id' => $patient,
                    'plan_no' => 'TP-DEMO-I2', 'status' => 'in_progress'])->value('id');

                foreach (self::SESSIONS as [$note, $path]) {
                    if (DB::table('treatment_sessions')->where(['clinic_id' => $clinicId, 'patient_id' => $patient, 'clinical_notes' => $note])->exists()) {
                        continue;
                    }
                    $now = now()->format('Y-m-d H:i:s');
                    $id = (int) DB::table('treatment_sessions')->insertGetId(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id, 'patient_id' => $patient,
                        'plan_id' => $plan, 'appointment_id' => null, 'dentist_id' => $dentist, 'room_id' => null, 'started_at' => null, 'completed_at' => null,
                        'status' => 'planned', 'clinical_notes' => $note, 'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now,
                        'signed_at' => null, 'signed_by' => null]);
                    $this->event($clinicId, $id, null, 'planned', $actor);
                    $audit->record('treatment_session.created', 'treatment_session', $id, source: 'console', clinicId: $clinicId, scope: 'clinic');

                    $from = 'planned';
                    foreach ($path as $to) {
                        $changes = ['status' => $to, 'updated_at' => $now];
                        if ($to === 'in_progress') {
                            $changes['started_at'] = $now;
                        } elseif ($to === 'completed') {
                            $changes['completed_at'] = $now;
                        } else {
                            $changes += ['signed_at' => $now, 'signed_by' => $actor];
                        }
                        DB::table('treatment_sessions')->where('id', $id)->update($changes);
                        $this->event($clinicId, $id, $from, $to, $actor);
                        $audit->record('treatment_session.'.['in_progress' => 'started', 'completed' => 'completed', 'signed' => 'signed'][$to], 'treatment_session', $id,
                            source: 'console', clinicId: $clinicId, scope: 'clinic');
                        $from = $to;
                    }
                }
            }
        });
    }

    private function event(int $clinicId, int $session, ?string $from, string $to, int $actor): void
    {
        DB::table('treatment_session_events')->insert(['clinic_id' => $clinicId, 'session_id' => $session,
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => now()->format('Y-m-d H:i:s')]);
    }
}
