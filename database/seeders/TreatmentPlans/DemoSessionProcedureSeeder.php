<?php

namespace Database\Seeders\TreatmentPlans;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: three fictional procedures in the demo in-progress treatment session of each demo clinic (made by
 * DemoTreatmentSessionSeeder, so run it first): one planned, one performed and one signed, all in AFN. The planned and
 * the performed one link to an accepted item of the session's plan when there is one with the same service and
 * currency, and otherwise stand alone. All notes are plainly synthetic ("Demo procedure note ..."). Local/testing only;
 * idempotent by session and note text; each step also writes its state-history event and a signed console audit without
 * any clinical text or fee; the whole batch rolls back if audit storage fails. The demo user stands in for the dentist
 * as actor: the service (not this seeder) enforces that only the session's dentist performs and signs.
 * Run with: php artisan db:seed --class="Database\Seeders\TreatmentPlans\DemoSessionProcedureSeeder"
 */
class DemoSessionProcedureSeeder extends Seeder
{
    /** FDI codes of the teeth each demo procedure covers (by note): a pair, one tooth, one tooth */
    private const TEETH = [
        'Demo procedure note planned (fictional).' => ['24', '25'],
        'Demo procedure note performed (fictional).' => ['16'],
        'Demo procedure note signed (fictional).' => ['26'],
    ];

    /** [note, service code, fee, path of states after planned, plan item priority to link or null] */
    private const PROCEDURES = [
        ['Demo procedure note planned (fictional).', 'DEMO-SVC-3', '800.50', [], 2],
        ['Demo procedure note performed (fictional).', 'DEMO-SVC-2', '1500.00', ['performed'], 1],
        ['Demo procedure note signed (fictional).', 'DEMO-SVC-1', '500.00', ['performed', 'signed'], null],
    ];

    private const AUDIT = ['performed' => 'performed', 'signed' => 'signed'];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo session procedures may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('session_procedures') || ! Schema::hasTable('treatment_sessions')) {
            return;
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo session procedures were skipped.');

            return;
        }

        DB::transaction(function () use ($audit, $actor): void {
            $sessions = DB::table('treatment_sessions')
                ->join('clinics', 'clinics.id', '=', 'treatment_sessions.clinic_id')
                ->whereIn('clinics.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where(['treatment_sessions.status' => 'in_progress', 'treatment_sessions.clinical_notes' => 'Demo session note in progress (fictional).'])
                ->orderBy('treatment_sessions.id')
                ->get(['treatment_sessions.id', 'treatment_sessions.clinic_id', 'treatment_sessions.plan_id']);

            foreach ($sessions as $session) {
                $clinicId = (int) $session->clinic_id;
                foreach (self::PROCEDURES as [$note, $code, $fee, $path, $priority]) {
                    $service = DB::table('clinic_services')->where('clinic_id', $clinicId)->whereRaw('lower(code) = ?', [strtolower($code)])->value('id');
                    $afn = DB::table('currencies')->where(['code' => 'AFN', 'is_active' => 1])->exists();
                    if ($service === null || ! $afn
                        || DB::table('session_procedures')->where(['session_id' => $session->id, 'notes' => $note])->exists()) {
                        continue;
                    }
                    $item = $session->plan_id === null || $priority === null ? null : DB::table('treatment_plan_items')
                        ->where(['clinic_id' => $clinicId, 'plan_id' => $session->plan_id, 'clinic_service_id' => $service,
                            'currency_code' => 'AFN', 'status' => 'accepted', 'priority' => $priority])->value('id');
                    $now = now()->format('Y-m-d H:i:s');
                    $id = (int) DB::table('session_procedures')->insertGetId(['clinic_id' => $clinicId, 'session_id' => $session->id, 'plan_item_id' => $item,
                        'clinic_service_id' => $service, 'actual_fee' => $fee, 'currency_code' => 'AFN', 'performed_at' => $now, 'status' => 'planned',
                        'notes' => $note, 'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now, 'signed_at' => null, 'signed_by' => null]);
                    $this->event($clinicId, $id, null, 'planned', $actor);
                    $audit->record('session_procedure.created', 'session_procedure', $id, source: 'console', clinicId: $clinicId, scope: 'clinic');

                    $this->teeth($audit, $clinicId, $id, $note, $actor, $now);

                    $from = 'planned';
                    foreach ($path as $to) {
                        $changes = ['status' => $to, 'updated_at' => $now];
                        if ($to === 'performed') {
                            $changes['performed_at'] = $now;
                        } else {
                            $changes += ['signed_at' => $now, 'signed_by' => $actor];
                        }
                        DB::table('session_procedures')->where('id', $id)->update($changes);
                        $this->event($clinicId, $id, $from, $to, $actor);
                        $audit->record('session_procedure.'.self::AUDIT[$to], 'session_procedure', $id, source: 'console', clinicId: $clinicId, scope: 'clinic');
                        $from = $to;
                    }
                }
            }
        });
    }

    /** Links the demo teeth while the procedure is still planned (afterwards they are frozen). */
    private function teeth(AuditTrail $audit, int $clinicId, int $procedure, string $note, int $actor, string $now): void
    {
        if (! Schema::hasTable('procedure_teeth')) {
            return;
        }
        foreach (self::TEETH[$note] ?? [] as $code) {
            $tooth = DB::table('teeth')->where('tooth_code', $code)->value('id');
            if ($tooth === null) {
                continue;
            }
            DB::table('procedure_teeth')->insert(['procedure_id' => $procedure, 'tooth_id' => $tooth, 'clinic_id' => $clinicId, 'created_by' => $actor, 'created_at' => $now]);
            $audit->record('procedure_tooth.added', 'procedure_tooth', $procedure, source: 'console', clinicId: $clinicId, scope: 'clinic');
        }
    }

    private function event(int $clinicId, int $procedure, ?string $from, string $to, int $actor): void
    {
        DB::table('session_procedure_events')->insert(['clinic_id' => $clinicId, 'procedure_id' => $procedure,
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => now()->format('Y-m-d H:i:s'), 'reason' => null]);
    }
}
