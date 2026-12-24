<?php

namespace Database\Seeders\Finance;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class AccountingPeriodSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (DB::table('clinics')->where('status', 'active')->orderBy('id')->get(['id']) as $clinic) {
            $entity = DB::table('clinic_legal_entities')->where('clinic_id', $clinic->id)->where('registration_status', 'registered')->orderBy('id')->first(['id']);
            if (! $entity || DB::table('accounting_periods')->where('clinic_id', $clinic->id)->where('legal_entity_id', $entity->id)->where('starts_on', '2026-01-01')->exists()) {
                continue;
            }
            DB::transaction(function () use ($clinic, $entity): void {
                $id = DB::table('accounting_periods')->insertGetId([
                    'clinic_id' => $clinic->id, 'legal_entity_id' => $entity->id, 'starts_on' => '2026-01-01',
                    'ends_on' => '2026-12-31', 'status' => 'open',
                ]);
                $this->audit()->record('clinic.accounting_period_created', 'accounting_period', $id, null, source: 'console', clinicId: $clinic->id, scope: 'clinic');
            });
        }
    }

    private function audit(): AuditTrail
    {
        return app(AuditTrail::class);
    }
}
