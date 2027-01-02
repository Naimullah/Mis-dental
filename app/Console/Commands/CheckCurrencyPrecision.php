<?php

namespace App\Console\Commands;

use App\Support\IsoCurrency;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CheckCurrencyPrecision extends Command
{
    protected $signature = 'catalog:check-currencies';

    protected $description = 'Report legacy ISO codes and precision discrepancies without changing monetary history';

    public function handle(): int
    {
        $units = IsoCurrency::units();
        $issues = 0;
        foreach (DB::table('currencies')->orderBy('code')->get(['code', 'minor_units']) as $row) {
            $expected = $units[$row->code] ?? null;
            if ($expected !== (int) $row->minor_units) {
                $this->warn($row->code.' stored '.$row->minor_units.', ISO '.($expected ?? 'unlisted'));
                $issues++;
            }
        }
        $this->info("Currencies requiring review: {$issues}");

        return $issues ? self::FAILURE : self::SUCCESS;
    }
}
