<?php

namespace Database\Seeders\Finance;

use App\Services\Finance\AccountBalanceService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoAccountBalanceSeeder extends Seeder
{
    public function run(AccountBalanceService $balances): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo balances require local or testing.');
        }

        // Limit initialization to the cashboxes used by the synthetic payment fixture.
        $accounts = DB::table('patient_payments as p')
            ->join('clinics as c', 'c.id', '=', 'p.clinic_id')
            ->whereIn('c.code', ['DEMO-KABUL', 'DEMO-HERAT'])
            ->where('p.idempotency_key', 'demo-payment-086')
            ->where('p.receipt_no', 'DEMO-086')
            ->get(['p.clinic_id', 'p.financial_account_id']);

        foreach ($accounts as $account) {
            $balances->rebuild($account->clinic_id, $account->financial_account_id);
        }
    }
}
