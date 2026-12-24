<?php

namespace Database\Seeders\Finance;

use App\Models\Finance\InvoiceItem;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: one fictional manual line (1 x 100 AFN, no tax) on each demo draft invoice that has no line, with the
 * invoice totals to match. Local/testing only; idempotent; a signed console audit (ids only) per line; the whole batch
 * rolls back if audit storage fails. Needs DemoInvoiceSeeder first.
 * Run with: php artisan db:seed --class="Database\Seeders\Finance\DemoInvoiceItemSeeder"
 */
class DemoInvoiceItemSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo invoice lines may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('invoice_items')) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            $invoices = DB::table('invoices')
                ->join('clinics', 'clinics.id', '=', 'invoices.clinic_id')
                ->whereIn('clinics.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where('invoices.status', 'draft')->where('invoices.notes', 'Demo invoice note (fictional).')
                ->where('invoices.currency_code', 'AFN')
                ->whereNotExists(fn ($lines) => $lines->selectRaw('1')->from('invoice_items')->whereColumn('invoice_items.invoice_id', 'invoices.id'))
                ->orderBy('invoices.id')->get(['invoices.id', 'invoices.clinic_id', 'invoices.created_by']);
            $now = now()->utc()->format('Y-m-d H:i:s');

            foreach ($invoices as $invoice) {
                $line = new InvoiceItem;
                $line->forceFill([
                    'clinic_id' => $invoice->clinic_id, 'invoice_id' => $invoice->id, 'description_snapshot' => 'Demo consultation (fictional).',
                    'quantity' => 1, 'unit_price_snapshot' => 100, 'line_total_snapshot' => 100,
                    'created_by' => $invoice->created_by, 'created_at' => $now, 'updated_at' => $now,
                ]);
                if (! $line->save()) {
                    throw new RuntimeException('Invoice line seed failed.');
                }
                DB::table('invoices')->where('id', $invoice->id)->update(['subtotal_snapshot' => 100, 'grand_total_snapshot' => 100, 'updated_at' => $now]);
                $audit->record('invoice_item.created', 'invoice_item', $line->getKey(), source: 'console', clinicId: (int) $invoice->clinic_id, scope: 'clinic');
            }
        });
    }
}
