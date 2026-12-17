<?php

namespace Database\Seeders\Reference;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Step 2e: sample fixed-date national holidays for 2027 (Afghanistan). Verify dates before real use. Idempotent. */
class PublicHolidaySeeder extends Seeder
{
    private const HOLIDAYS = [
        ['2027-03-21', 'Nowruz'],
        ['2027-08-19', 'Independence Day'],
    ];

    public function run(): void
    {
        $this->call(CountrySeeder::class);

        DB::transaction(function (): void {
            foreach (self::HOLIDAYS as [$date, $name]) {
                $exists = DB::table('public_holidays')
                    ->where(['country_code' => 'AF', 'holiday_date' => $date, 'name' => $name])->exists();
                if (! $exists) {
                    DB::table('public_holidays')->insert([
                        'country_code' => 'AF', 'administrative_area_id' => null,
                        'holiday_date' => $date, 'name' => $name, 'status' => 'active',
                    ]);
                }
            }
        });
    }
}
