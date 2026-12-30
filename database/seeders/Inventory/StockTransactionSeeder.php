<?php

namespace Database\Seeders\Inventory;

use App\Models\Inventory\StockTransaction;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class StockTransactionSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }
        DB::transaction(function () use ($audit): void {
            $branches = DB::table('clinic_branches as b')->join('clinics as c', 'c.id', '=', 'b.clinic_id')
                ->whereIn('c.code', ['DEMO-KABUL', 'DEMO-HERAT'])->where('c.status', 'active')->where('b.status', 'active')
                ->orderBy('b.id')->lockForUpdate()->get(['b.id', 'b.clinic_id']);
            foreach ($branches as $branch) {
                $number = 'DEMO-ADJ-'.$branch->id;
                if (StockTransaction::where('clinic_id', $branch->clinic_id)->where('transaction_no', $number)->exists()) {
                    continue;
                }
                $row = StockTransaction::factory()->forBranch($branch->clinic_id, $branch->id)->create(['transaction_no' => $number]);
                $log = $audit->record('stock_transaction.seeded', 'stock_transaction', $row->id, source: 'console', clinicId: $branch->clinic_id);
                $audit->recordChanges($log, ['transaction_no' => [null, $number], 'branch_id' => [null, (string) $branch->id],
                    'transaction_type' => [null, $row->transaction_type->value]]);
            }
        });
    }
}
