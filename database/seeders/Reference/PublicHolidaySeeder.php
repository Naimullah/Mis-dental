<?php

namespace Database\Seeders\Reference;

use App\Enums\PublicHolidayStatus;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Table 093: two fixed-date national holidays of Afghanistan for 2027, loaded as **draft** because the dates have not
 * been verified; nobody confirms them here. No other country gets invented holidays.
 *
 * Idempotent: an existing country, nationwide row, date and name is left exactly as it is, in any state (a confirmed,
 * cancelled or renamed row is never put back). One signed console audit entry per inserted row; the whole batch rolls
 * back if audit storage fails. Runs in local and testing only; elsewhere it does nothing and says so.
 */
class PublicHolidaySeeder extends Seeder
{
    private const HOLIDAYS = [
        ['2027-03-21', 'Nowruz'],
        ['2027-08-19', 'Independence Day'],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Public holidays are seeded in local and testing environments only; skipped.');

            return;
        }

        $this->call(CountrySeeder::class);

        DB::transaction(function () use ($audit): void {
            foreach (self::HOLIDAYS as [$date, $name]) {
                $exists = DB::table('public_holidays')
                    ->where(['country_code' => 'AF', 'holiday_date' => $date, 'name' => $name])->whereNull('administrative_area_id')->exists();
                if ($exists) {
                    continue;
                }

                $id = DB::table('public_holidays')->insertGetId([
                    'country_code' => 'AF', 'administrative_area_id' => null,
                    'holiday_date' => $date, 'name' => $name, 'status' => PublicHolidayStatus::Draft->value,
                ]);
                $audit->record('public_holiday.created', 'public_holiday', $id, source: 'console');
            }
        });
    }
}
