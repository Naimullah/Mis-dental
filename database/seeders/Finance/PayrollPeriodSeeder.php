<?php

namespace Database\Seeders\Finance;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: one open period per active clinic. Local and test SQLite only. */
final class PayrollPeriodSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (DB::table('clinics')->where('status', 'active')->orderBy('id')->get(['id']) as $clinic) {
            $entity = DB::table('clinic_legal_entities')->where('clinic_id', $clinic->id)->where('registration_status', 'registered')->orderBy('id')->first(['id']);
            // A legal entity that already has any period is left alone, so the seed never overlaps.
            if (! $entity || DB::table('payroll_periods')->where('clinic_id', $clinic->id)->where('legal_entity_id', $entity->id)->exists()) {
                continue;
            }
            DB::transaction(function () use ($clinic, $entity): void {
                $id = DB::table('payroll_periods')->insertGetId([
                    'clinic_id' => $clinic->id, 'legal_entity_id' => $entity->id, 'start_date' => '2026-01-01',
                    'end_date' => '2026-01-31', 'payment_due_on' => '2026-02-05', 'status' => 'open',
                ]);
                app(AuditTrail::class)->record('clinic.payroll_period_created', 'payroll_period', $id, null, source: 'console', clinicId: $clinic->id, scope: 'clinic');
            });
        }
    }
}
