<?php

namespace Database\Seeders\Inventory;

use App\Models\Inventory\SupplierInvoice;
use App\Models\Inventory\SupplierInvoiceItem;
use App\Services\Audit\AuditTrail;
use App\Services\Inventory\SupplierInvoiceItems;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: one line on each demo bill that has something received to bill. Local and test only. */
final class SupplierInvoiceItemSeeder extends Seeder
{
    public function run(SupplierInvoiceItems $items, AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($items, $audit): void {
            foreach (SupplierInvoice::where(['supplier_invoice_no' => 'DEMO-INV', 'status' => 'draft'])->get() as $invoice) {
                $key = ['clinic_id' => $invoice->clinic_id, 'supplier_invoice_id' => $invoice->id];
                $source = $items->billable($invoice)->first(fn (array $row): bool => $row['open_quantity'] !== '0.0000');
                if ($source === null || SupplierInvoiceItem::where($key)->exists()) {
                    continue;
                }
                $line = new SupplierInvoiceItem(['quantity' => '1', 'unit_price' => $source['order_price']]);
                if (! $line->forceFill([...$key, 'goods_receipt_item_id' => $source['id'], 'item_id' => $source['item_id'],
                    'line_amount' => $source['order_price']])->save()) {
                    throw new \RuntimeException('Supplier invoice line seed cancelled.');
                }
                $audit->record('clinic.supplier_invoice_item_seeded', 'supplier_invoice_item', $line->id, source: 'console',
                    clinicId: $invoice->clinic_id, scope: 'clinic');
            }
        });
    }
}
