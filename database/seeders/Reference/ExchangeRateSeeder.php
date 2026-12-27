<?php

namespace Database\Seeders\Reference;

use App\Models\ExchangeRates\ExchangeRate;
use App\Services\Audit\MasterDataAudit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data: one made-up US dollar to afghani rate, marked as demo. It is not a real rate.
 * Local and test only.
 */
final class ExchangeRateSeeder extends Seeder
{
    private const SOURCE = 'Demo data (not a real rate)';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || DB::table('currencies')->whereIn('code', ['USD', 'AFN'])->count() !== 2
            || ExchangeRate::withTrashed()->where('source_name', self::SOURCE)->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $rate = new ExchangeRate;
            $rate->forceFill(['base_currency_code' => 'USD', 'quote_currency_code' => 'AFN', 'exchange_rate' => '70',
                'rate_date' => '2026-01-01', 'source_name' => self::SOURCE]);
            app(MasterDataAudit::class)->save($rate, 'exchange_rate');
        });
    }
}
