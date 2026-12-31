<?php

namespace Database\Seeders\TreatmentPlans;

use App\Models\TreatmentPlans\TreatmentPlan;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: fictional clinic services (with an AFN price each) and treatment plan items at the main branch of
 * each demo clinic, for the demo dentist and the demo patient PT-000001. Two plans are made (an item may only be added
 * to a draft plan): TP-DEMO-I1 stays a draft with two proposed items; TP-DEMO-I2 is proposed, accepted (its items
 * become accepted) and started, then one item is marked done and the other cancelled. Each item links an open
 * (provisional or confirmed) demo diagnosis of the patient, so run it after DemoDiagnosisSeeder; without one, or
 * without the AFN currency, a clinic is skipped. A plan past draft also needs a given treatment-type consent of the
 * patient (the demo consent seeder makes some); without one only TP-DEMO-I1 is made. Local/testing only; idempotent by
 * plan number; each step also writes its state-history event and a signed console audit without any fee or diagnosis;
 * the whole batch rolls back if audit storage fails. The demo user stands in for the dentist as actor; the service
 * (not this seeder) enforces who may act.
 * Run with: php artisan db:seed --class="Database\Seeders\TreatmentPlans\DemoTreatmentPlanItemSeeder"
 */
class DemoTreatmentPlanItemSeeder extends Seeder
{
    /** [code, display name, price in AFN] */
    private const SERVICES = [
        ['DEMO-SVC-1', 'Demo consultation (fictional)', '500.00'],
        ['DEMO-SVC-2', 'Demo filling (fictional)', '1500.00'],
        ['DEMO-SVC-3', 'Demo scaling (fictional)', '800.00'],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo treatment plan items may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('treatment_plan_items') || ! DB::table('currencies')->where('code', 'AFN')->exists()) {
            return;
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo treatment plan items were skipped.');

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
                $diagnosis = $patient === null ? null : DB::table('diagnoses')->where(['clinic_id' => $clinicId, 'patient_id' => $patient])
                    ->whereIn('status', ['provisional', 'confirmed'])->orderBy('id')->value('id');
                if ($dentist === null || $patient === null || $diagnosis === null) {
                    continue;
                }
                $services = $this->services($clinicId);
                $consent = $this->consent($clinicId, (int) $patient);

                foreach ([['TP-DEMO-I1', false], ['TP-DEMO-I2', true]] as [$planNo, $advance]) {
                    if (TreatmentPlan::where(['clinic_id' => $clinicId, 'plan_no' => $planNo])->exists() || ($advance && $consent === null)) {
                        continue;
                    }
                    $plan = new TreatmentPlan(['primary_dentist_id' => $dentist, 'plan_date' => now()->subDay()->format('Y-m-d'),
                        'notes' => 'Demo plan with items '.$planNo.' (fictional).', 'consent_id' => $advance ? $consent : null]);
                    $plan->forceFill(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id, 'patient_id' => $patient,
                        'plan_no' => $planNo, 'status' => 'draft', 'created_by' => $actor]);
                    throw_unless($plan->save(), new RuntimeException('Treatment plan item seed failed.'));
                    $this->planEvent($plan, null, 'draft', $actor);
                    $audit->record('treatment_plan.created', 'treatment_plan', $plan->getKey(), source: 'console', clinicId: $clinicId, scope: 'clinic');

                    $items = [];
                    foreach ([0, 1] as $n) {
                        $items[] = $this->item($audit, $plan, (int) $diagnosis, $services[$n === 0 ? 1 : 2], $n + 1, $actor);
                    }
                    // Teeth are added while the plan is still a draft: a two-tooth item and a one-tooth item.
                    $this->teeth($audit, $clinicId, $items[0], ['24', '25'], $actor);
                    $this->teeth($audit, $clinicId, $items[1], ['16'], $actor);
                    if ($advance) {
                        $this->movePlan($audit, $plan, 'draft', 'proposed', $actor);
                        $this->movePlan($audit, $plan, 'proposed', 'accepted', $actor);
                        foreach ($items as $item) {
                            $this->moveItem($audit, $clinicId, $item, 'proposed', 'accepted', $actor);
                        }
                        $this->movePlan($audit, $plan, 'accepted', 'in_progress', $actor);
                        $this->moveItem($audit, $clinicId, $items[0], 'accepted', 'done', $actor);
                        $this->moveItem($audit, $clinicId, $items[1], 'accepted', 'cancelled', $actor);
                    }
                }
            }
        });
    }

    /**
     * The demo clinic services of a clinic, made with an AFN price when missing.
     *
     * @return list<int>
     */
    private function services(int $clinicId): array
    {
        $ids = [];
        foreach (self::SERVICES as [$code, $name, $price]) {
            $id = DB::table('clinic_services')->where('clinic_id', $clinicId)->whereRaw('lower(code) = ?', [strtolower($code)])->value('id');
            if ($id === null) {
                $id = DB::table('clinic_services')->insertGetId(['clinic_id' => $clinicId, 'service_id' => null, 'code' => $code, 'display_name' => $name, 'is_active' => 1]);
                DB::table('clinic_service_prices')->insert(['clinic_id' => $clinicId, 'clinic_service_id' => $id, 'currency_code' => 'AFN', 'unit_price' => $price,
                    'effective_from' => now()->subYear()->format('Y-m-d'), 'effective_to' => null, 'is_active' => 1]);
            }
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /** A given treatment-type consent of the patient, if any. */
    private function consent(int $clinicId, int $patientId): ?int
    {
        $id = DB::table('patient_consents as c')
            ->join('consent_template_versions as v', 'v.id', '=', 'c.template_version_id')
            ->join('consent_templates as t', 't.id', '=', 'v.template_id')
            ->where(['c.clinic_id' => $clinicId, 'c.patient_id' => $patientId, 'c.consent_status' => 'given'])
            ->whereIn('t.consent_type', DemoTreatmentPlanSeeder::CONSENT_TYPES)->orderBy('c.id')->value('c.id');

        return $id === null ? null : (int) $id;
    }

    private function item(AuditTrail $audit, TreatmentPlan $plan, int $diagnosis, int $service, int $priority, int $actor): int
    {
        $now = now()->format('Y-m-d H:i:s');
        $id = (int) DB::table('treatment_plan_items')->insertGetId(['clinic_id' => $plan->clinic_id, 'branch_id' => $plan->branch_id, 'patient_id' => $plan->patient_id,
            'plan_id' => $plan->getKey(), 'diagnosis_id' => $diagnosis, 'clinic_service_id' => $service, 'estimated_fee' => $priority === 1 ? '1500.00' : '800.50',
            'currency_code' => 'AFN', 'priority' => $priority, 'status' => 'proposed', 'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now]);
        $this->itemEvent((int) $plan->clinic_id, $id, null, 'proposed', $actor);
        $audit->record('treatment_plan_item.created', 'treatment_plan_item', $id, source: 'console', clinicId: (int) $plan->clinic_id, scope: 'clinic');

        return $id;
    }

    /** @param list<string> $codes */
    private function teeth(AuditTrail $audit, int $clinicId, int $item, array $codes, int $actor): void
    {
        if (! Schema::hasTable('treatment_plan_item_teeth')) {
            return;
        }
        foreach (DB::table('teeth')->whereIn('tooth_code', $codes)->orderBy('id')->pluck('id') as $tooth) {
            DB::table('treatment_plan_item_teeth')->insert(['plan_item_id' => $item, 'tooth_id' => $tooth, 'clinic_id' => $clinicId, 'created_by' => $actor,
                'created_at' => now()->format('Y-m-d H:i:s')]);
            $audit->record('treatment_plan_item_tooth.added', 'treatment_plan_item_tooth', $item, source: 'console', clinicId: $clinicId, scope: 'clinic');
        }
    }

    private function movePlan(AuditTrail $audit, TreatmentPlan $plan, string $from, string $to, int $actor): void
    {
        $plan->forceFill(['status' => $to]);
        throw_unless($plan->save(), new RuntimeException('Treatment plan item seed failed.'));
        $this->planEvent($plan, $from, $to, $actor);
        $audit->record('treatment_plan.'.['proposed' => 'proposed', 'accepted' => 'accepted', 'in_progress' => 'started'][$to], 'treatment_plan', $plan->getKey(),
            source: 'console', clinicId: (int) $plan->clinic_id, scope: 'clinic');
    }

    private function moveItem(AuditTrail $audit, int $clinicId, int $id, string $from, string $to, int $actor): void
    {
        DB::table('treatment_plan_items')->where('id', $id)->update(['status' => $to, 'updated_at' => now()->format('Y-m-d H:i:s')]);
        $this->itemEvent($clinicId, $id, $from, $to, $actor);
        $audit->record('treatment_plan_item.'.['accepted' => 'accepted', 'done' => 'completed', 'cancelled' => 'cancelled'][$to], 'treatment_plan_item', $id,
            source: 'console', clinicId: $clinicId, scope: 'clinic');
    }

    private function planEvent(TreatmentPlan $plan, ?string $from, string $to, int $actor): void
    {
        DB::table('treatment_plan_events')->insert(['clinic_id' => $plan->clinic_id, 'plan_id' => $plan->getKey(),
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => now()->format('Y-m-d H:i:s')]);
    }

    private function itemEvent(int $clinicId, int $item, ?string $from, string $to, int $actor): void
    {
        DB::table('treatment_plan_item_events')->insert(['clinic_id' => $clinicId, 'item_id' => $item,
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => now()->format('Y-m-d H:i:s')]);
    }
}
