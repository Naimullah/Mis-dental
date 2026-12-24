<?php

namespace Database\Seeders\Finance;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: tooth 16 on each demo manual line of a demo draft invoice that has no tooth. Local/testing only;
 * idempotent; a signed console audit per link; the whole batch rolls back if audit storage fails. Needs
 * DemoInvoiceItemSeeder first.
 * Run with: php artisan db:seed --class="Database\Seeders\Finance\DemoInvoiceItemToothSeeder"
 */
class DemoInvoiceItemToothSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo invoice line teeth may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('invoice_item_teeth')) {
            return;
        }
        $tooth = DB::table('teeth')->where('tooth_code', '16')->value('id');
        if ($tooth === null) {
            return;
        }

        DB::transaction(function () use ($audit, $tooth): void {
            $lines = DB::table('invoice_items as l')
                ->join('invoices as i', 'i.id', '=', 'l.invoice_id')
                ->join('clinics as c', 'c.id', '=', 'l.clinic_id')
                ->whereIn('c.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where('i.status', 'draft')->whereNull('l.procedure_id')->where('l.description_snapshot', 'Demo consultation (fictional).')
                ->whereNotExists(fn ($teeth) => $teeth->selectRaw('1')->from('invoice_item_teeth as t')->whereColumn('t.invoice_item_id', 'l.id'))
                ->orderBy('l.id')->get(['l.id', 'l.clinic_id', 'l.created_by']);
            $now = now()->utc()->format('Y-m-d H:i:s');

            foreach ($lines as $line) {
                DB::table('invoice_item_teeth')->insert(['invoice_item_id' => $line->id, 'tooth_id' => $tooth, 'clinic_id' => $line->clinic_id,
                    'created_by' => $line->created_by, 'created_at' => $now]);
                $event = $audit->record('invoice_item_tooth.added', 'invoice_item_tooth', (int) $line->id, source: 'console', clinicId: (int) $line->clinic_id, scope: 'clinic');
                $audit->recordChanges($event, ['tooth_id' => [null, (string) $tooth]]);
            }
        });
    }
}
