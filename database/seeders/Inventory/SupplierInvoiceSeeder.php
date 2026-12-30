<?php

namespace Database\Seeders\Inventory;

use App\Models\Inventory\SupplierInvoice;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: one made-up draft bill from each demo supplier. Local and test only. */
final class SupplierInvoiceSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }
        $actor = DB::table('users')->where(['scope' => 'platform', 'is_active' => true])->orderBy('id')->value('id');
        if ($actor === null || ! DB::table('currencies')->where(['code' => 'AFN', 'is_active' => true])->exists()) {
            return;
        }

        DB::transaction(function () use ($audit, $actor): void {
            foreach (DB::table('suppliers')->whereNull('deleted_at')->orderBy('id')->get(['id', 'clinic_id'])->unique('clinic_id') as $supplier) {
                $key = ['clinic_id' => $supplier->clinic_id, 'supplier_id' => $supplier->id, 'supplier_invoice_no' => 'DEMO-INV'];
                if (SupplierInvoice::where($key)->exists()) {
                    continue;
                }
                $invoice = new SupplierInvoice(['supplier_id' => $supplier->id, 'supplier_invoice_no' => 'DEMO-INV',
                    'invoice_date' => now()->utc()->toDateString(), 'currency_code' => 'AFN', 'total_amount' => '1000']);
                if (! $invoice->forceFill(['clinic_id' => $supplier->clinic_id, 'created_by' => $actor,
                    'created_at' => now()->utc()->format('Y-m-d H:i:s')])->save()) {
                    throw new \RuntimeException('Supplier invoice seed cancelled.');
                }
                $audit->record('clinic.supplier_invoice_seeded', 'supplier_invoice', $invoice->id, source: 'console',
                    clinicId: $supplier->clinic_id, scope: 'clinic');
            }
        });
    }
}
