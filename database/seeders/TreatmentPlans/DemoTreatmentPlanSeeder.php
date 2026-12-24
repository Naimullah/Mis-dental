<?php

namespace Database\Seeders\TreatmentPlans;

use App\Models\TreatmentPlans\TreatmentPlan;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: fictional treatment plans at the main branch of each demo clinic, for the demo dentist and the demo
 * patients PT-000001 and PT-000002: a draft, a draft cancelled, a plan proposed and then rejected, and a plan that was
 * accepted and then replaced by a new version that is accepted and running (the old one becomes superseded). The notes
 * are plainly synthetic ("Demo plan ..."). A plan past draft needs a given treatment-type consent of that patient (the
 * demo consent seeder makes some); a plan without one is skipped. Local/testing only; idempotent by plan number
 * (TP-DEMO-n); each step also writes its state-history event; a signed console audit per step without any notes; the
 * whole batch rolls back if audit storage fails. The demo user stands in for the dentist as actor; the service (not this
 * seeder) enforces who may act. Skips when demo data is missing; run it after DemoPatientConsentSeeder.
 * Run with: php artisan db:seed --class="Database\Seeders\TreatmentPlans\DemoTreatmentPlanSeeder"
 */
class DemoTreatmentPlanSeeder extends Seeder
{
    /** Treatment-type consent templates (not anaesthesia, radiography or photography). */
    public const CONSENT_TYPES = ['GENERAL', 'SURGICAL', 'ENDODONTIC', 'IMPLANT', 'ORTHODONTIC']; // same as config/treatment-plans.php

    /** [number, patient no, later states in order, number of the plan it replaces] */
    private const PLANS = [
        [1, 'PT-000001', ['proposed', 'accepted'], null],
        [2, 'PT-000002', ['proposed', 'rejected'], null],
        [3, 'PT-000002', [], null],
        [4, 'PT-000001', ['cancelled'], null],
        [5, 'PT-000001', ['proposed', 'accepted', 'in_progress'], 1],
    ];

    private const EVENT = ['proposed' => 'proposed', 'accepted' => 'accepted', 'rejected' => 'rejected', 'in_progress' => 'started',
        'completed' => 'completed', 'cancelled' => 'cancelled', 'superseded' => 'superseded'];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo treatment plans may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('treatment_plans')) {
            return;
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo treatment plans were skipped.');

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
                $patients = DB::table('patients')->where('clinic_id', $clinicId)->pluck('id', 'patient_no');
                if ($dentist === null) {
                    continue;
                }

                foreach ($this->plans() as [$number, $patientNo, $path, $replaces]) {
                    $planNo = 'TP-DEMO-'.$number;
                    if (! $patients->has($patientNo) || TreatmentPlan::where(['clinic_id' => $clinicId, 'plan_no' => $planNo])->exists()) {
                        continue;
                    }
                    $needsConsent = array_diff($path, ['cancelled']) !== [];
                    $consent = $this->consent($clinicId, (int) $patients[$patientNo]);
                    $old = $replaces === null ? null : TreatmentPlan::where(['clinic_id' => $clinicId, 'plan_no' => 'TP-DEMO-'.$replaces])->first();
                    if (($needsConsent && $consent === null) || ($replaces !== null && $old === null)) {
                        continue;
                    }

                    $plan = new TreatmentPlan(['primary_dentist_id' => $dentist, 'plan_date' => now()->subDay()->format('Y-m-d'),
                        'notes' => 'Demo plan '.$number.' (fictional).', 'consent_id' => $needsConsent ? $consent : null]);
                    $plan->forceFill(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id, 'patient_id' => $patients[$patientNo],
                        'plan_no' => $planNo, 'status' => 'draft', 'created_by' => $actor, 'supersedes_plan_id' => $old?->getKey()]);
                    if (! $plan->save()) {
                        throw new RuntimeException('Treatment plan seed failed.');
                    }
                    $this->event($plan, null, 'draft', $actor);
                    $audit->record('treatment_plan.created', 'treatment_plan', $plan->getKey(), source: 'console', clinicId: $clinicId, scope: 'clinic');

                    $from = 'draft';
                    foreach ($path as $to) {
                        $this->move($audit, $plan, $from, $to, $actor);
                        $from = $to;
                    }
                    if ($old !== null && in_array($from, ['accepted', 'in_progress'], true)) {
                        $this->move($audit, $old, 'accepted', 'superseded', $actor);
                    }
                }
            }
        });
    }

    /** @return list<array{int, string, list<string>, int|null}> */
    private function plans(): array
    {
        return self::PLANS;
    }

    /** A given treatment-type consent of the patient, if any. */
    private function consent(int $clinicId, int $patientId): ?int
    {
        $id = DB::table('patient_consents as c')
            ->join('consent_template_versions as v', 'v.id', '=', 'c.template_version_id')
            ->join('consent_templates as t', 't.id', '=', 'v.template_id')
            ->where(['c.clinic_id' => $clinicId, 'c.patient_id' => $patientId, 'c.consent_status' => 'given'])
            ->whereIn('t.consent_type', self::CONSENT_TYPES)->orderBy('c.id')->value('c.id');

        return $id === null ? null : (int) $id;
    }

    private function move(AuditTrail $audit, TreatmentPlan $plan, string $from, string $to, int $actor): void
    {
        $plan->forceFill(['status' => $to]);
        if (! $plan->save()) {
            throw new RuntimeException('Treatment plan seed failed.');
        }
        $this->event($plan, $from, $to, $actor);
        $audit->record('treatment_plan.'.self::EVENT[$to], 'treatment_plan', $plan->getKey(), source: 'console', clinicId: (int) $plan->clinic_id, scope: 'clinic');
    }

    private function event(TreatmentPlan $plan, ?string $from, string $to, int $actor): void
    {
        DB::table('treatment_plan_events')->insert(['clinic_id' => $plan->clinic_id, 'plan_id' => $plan->getKey(),
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => now()->format('Y-m-d H:i:s')]);
    }
}
