<?php

namespace Database\Seeders\Inventory;

use App\Services\Inventory\StockBalances;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt in after posting demo stock. Never invent opening quantities. */
final class StockBalanceSeeder extends Seeder
{
    public function run(StockBalances $balances): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $ids = DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->orderBy('id')->pluck('id');
        foreach ($ids as $clinicId) {
            $balances->rebuild((int) $clinicId);
        }
    }
}
