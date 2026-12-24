<?php

namespace Database\Seeders\Finance;

use App\Models\Finance\Invoice;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: one fictional draft invoice (zero totals, AFN) for the first demo patient at the main branch of each
 * demo clinic. No invoice is issued: issuing needs invoice lines. Local/testing only; idempotent by patient and note;
 * a state-history event and a signed console audit (ids only) per insert; the whole batch rolls back if audit storage
 * fails. Needs the demo patients; does nothing when they, the legal entity or the currency are missing.
 * Run with: php artisan db:seed --class="Database\Seeders\Finance\DemoInvoiceSeeder"
 */
class DemoInvoiceSeeder extends Seeder
{
    private const NOTE = 'Demo invoice note (fictional).';

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo invoices may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('invoices') || ! DB::table('currencies')->where('code', 'AFN')->exists()) {
            return;
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo invoices were skipped.');

            return;
        }

        DB::transaction(function () use ($audit, $actor): void {
            $rows = DB::table('patients')
                ->join('clinics', 'clinics.id', '=', 'patients.clinic_id')
                ->join('clinic_branches', fn ($join) => $join->on('clinic_branches.clinic_id', '=', 'clinics.id')->where('clinic_branches.is_main_branch', 1))
                ->whereIn('clinics.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where('patients.patient_no', 'PT-000001')->where('patients.status', 'active')
                ->whereNotNull('clinic_branches.legal_entity_id')->where('clinic_branches.status', '!=', 'closed')
                ->orderBy('clinics.id')
                ->get(['patients.id as patient_id', 'clinics.id as clinic_id', 'clinic_branches.id as branch_id', 'clinic_branches.legal_entity_id']);
            $now = now()->utc()->format('Y-m-d H:i:s');

            foreach ($rows as $row) {
                if (Invoice::query()->where(['clinic_id' => $row->clinic_id, 'patient_id' => $row->patient_id, 'notes' => self::NOTE])->exists()) {
                    continue;
                }

                $invoice = new Invoice(['notes' => self::NOTE]);
                $invoice->forceFill([
                    'clinic_id' => $row->clinic_id, 'branch_id' => $row->branch_id, 'legal_entity_id' => $row->legal_entity_id,
                    'patient_id' => $row->patient_id, 'currency_code' => 'AFN', 'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now,
                ]);
                if (! $invoice->save()) {
                    throw new RuntimeException('Invoice seed failed.');
                }
                DB::table('invoice_events')->insert(['clinic_id' => $row->clinic_id, 'invoice_id' => $invoice->getKey(),
                    'from_status' => null, 'to_status' => 'draft', 'actor_id' => $actor, 'occurred_at' => $now]);
                $audit->record('invoice.created', 'invoice', $invoice->getKey(), source: 'console', clinicId: (int) $row->clinic_id, scope: 'clinic');
            }
        });
    }
}
