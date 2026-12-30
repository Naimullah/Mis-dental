<?php

namespace Database\Seeders\Inventory;

use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\StockTransaction;
use App\Models\Inventory\StockTransactionLine;
use App\Services\Inventory\StockLineAudit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class StockTransactionLineSeeder extends Seeder
{
    public function run(StockLineAudit $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }
        DB::transaction(function () use ($audit): void {
            $branches = DB::table('clinic_branches as b')->join('clinics as c', 'c.id', '=', 'b.clinic_id')
                ->join('currencies as m', 'm.code', '=', 'b.currency_code')
                ->whereIn('c.code', ['DEMO-KABUL', 'DEMO-HERAT'])->where('c.status', 'active')->where('b.status', 'active')
                ->where('m.is_active', true)->get(['b.id', 'b.clinic_id', 'm.code', 'm.minor_units']);
            foreach ($branches as $branch) {
                $header = StockTransaction::where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->id)
                    ->where('transaction_no', 'DEMO-ADJ-'.$branch->id)->where('transaction_type', 'adjustment')
                    ->whereNull('posted_at')->lockForUpdate()->first();
                if (! $header || StockTransactionLine::where('clinic_id', $branch->clinic_id)->where('transaction_id', $header->id)->exists()) {
                    continue;
                }
                $item = InventoryItem::where('clinic_id', $branch->clinic_id)->where('sku', 'MIRROR')->where('lot_tracking', false)->where('is_active', true)->first();
                $location = DB::table('stock_locations')->where('clinic_id', $branch->clinic_id)->where('branch_id', $branch->id)
                    ->whereNull('deleted_at')->where('status', 'active')->orderBy('id')->value('id');
                if ($item && $location) {
                    $line = StockTransactionLine::factory()->forTransaction($header)->create(['item_id' => $item->id, 'stock_location_id' => $location]);
                    $audit->record($line, null, $branch->code, (int) $branch->minor_units, $item->base_unit_code);
                }
            }
        });
    }
}
