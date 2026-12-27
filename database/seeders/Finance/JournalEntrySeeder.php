<?php

namespace Database\Seeders\Finance;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: one draft for each registered clinic without an entry. Local and test SQLite only. */
final class JournalEntrySeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (DB::table('clinics')->orderBy('id')->pluck('id') as $clinic) {
            $entity = DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->where('registration_status', 'registered')->orderBy('id')->value('id');
            $currency = DB::table('clinic_branches')->where('clinic_id', $clinic)->orderByDesc('is_main_branch')->orderBy('id')->value('currency_code');
            $user = DB::table('user_branch_memberships')->where('clinic_id', $clinic)->orderBy('id')->value('user_id');
            if ($entity === null || $currency === null || $user === null || DB::table('journal_entries')->where('clinic_id', $clinic)->exists()) {
                continue;
            }
            DB::transaction(function () use ($clinic, $entity, $currency, $user): void {
                $id = DB::table('journal_entries')->insertGetId([
                    'clinic_id' => $clinic, 'legal_entity_id' => $entity, 'journal_no' => 'JE-000001', 'accounting_date' => now()->toDateString(),
                    'currency_code' => $currency, 'description' => 'Demo draft entry', 'source_module' => 'manual',
                    'source_event_key' => 'demo', 'created_by' => $user, 'created_at' => now()->utc(),
                ]);
                app(AuditTrail::class)->record('clinic.journal_entry_created', 'journal_entry', $id, null, source: 'console', clinicId: $clinic, scope: 'clinic');
            });
        }
    }
}
