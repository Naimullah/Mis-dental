<?php

namespace Database\Seeders\Inventory;

use App\Models\Inventory\PurchaseOrder;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class PurchaseOrderSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        DB::transaction(function () use ($audit): void {
            $branches = DB::table('clinic_branches as b')
                ->join('clinics as c', 'c.id', '=', 'b.clinic_id')
                ->join('currencies as m', 'm.code', '=', 'b.currency_code')
                ->where('c.status', 'active')->where('b.status', 'active')->where('m.is_active', true)
                ->get(['b.id', 'b.clinic_id', 'b.currency_code']);
            foreach ($branches as $branch) {
                $number = 'DEMO-PO-'.$branch->id;
                if (PurchaseOrder::withTrashed()->where('clinic_id', $branch->clinic_id)->where('po_no', $number)->exists()) {
                    continue;
                }
                $order = PurchaseOrder::factory()->create([
                    'clinic_id' => $branch->clinic_id, 'branch_id' => $branch->id,
                    'po_no' => $number, 'currency_code' => $branch->currency_code,
                ]);
                $audit->record('purchase_order.seeded', 'purchase_order', $order->id, source: 'console', clinicId: $branch->clinic_id);
            }
        });
    }
}
