<?php

namespace Database\Seeders\Reference;

use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\MeasurementUnitTranslation;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Table 122 starter units. An existing or archived code is left as it is; each insert is audited. */
class MeasurementUnitSeeder extends Seeder
{
    /** code => [name, dimension, decimal places] */
    public const UNITS = [
        'pcs' => ['Piece', 'count', 0],
        'box' => ['Box', 'count', 0],
        'pack' => ['Pack', 'count', 0],
        'pair' => ['Pair', 'count', 0],
        'set' => ['Set', 'count', 0],
        'mg' => ['Milligram', 'mass', 3],
        'g' => ['Gram', 'mass', 3],
        'kg' => ['Kilogram', 'mass', 3],
        'ml' => ['Millilitre', 'volume', 3],
        'l' => ['Litre', 'volume', 3],
        'mm' => ['Millimetre', 'length', 2],
        'cm' => ['Centimetre', 'length', 2],
        'm' => ['Metre', 'length', 2],
    ];

    /** Table 129 sample names (machine drafted): code => [[fa-AF name, short label], [ps-AF name, short label]] */
    public const TRANSLATIONS = [
        'pcs' => [['عدد', 'عدد'], ['دانه', 'دانه']],
        'box' => [['قطی', 'قطی'], ['بکس', 'بکس']],
        'pack' => [['بسته', 'بسته'], ['کڅوړه', 'کڅوړه']],
        'pair' => [['جوره', 'جوره'], ['جوړه', 'جوړه']],
        'set' => [['ست', 'ست'], ['سیټ', 'سیټ']],
        'mg' => [['میلی‌گرام', 'ملګ'], ['ملي ګرام', 'ملګ']],
        'g' => [['گرام', 'گ'], ['ګرام', 'ګ']],
        'kg' => [['کیلوگرام', 'کیلو'], ['کیلو ګرام', 'کیلو']],
        'ml' => [['میلی‌لیتر', 'مل'], ['ملي لیتر', 'مل']],
        'l' => [['لیتر', 'لیتر'], ['لیتر', 'لیتر']],
        'mm' => [['میلی‌متر', 'ملم'], ['ملي متر', 'ملم']],
        'cm' => [['سانتی‌متر', 'سم'], ['سانتي متر', 'سم']],
        'm' => [['متر', 'متر'], ['متر', 'متر']],
    ];

    public function run(AuditTrail $audit): void
    {
        DB::transaction(function () use ($audit): void {
            foreach (self::UNITS as $code => [$name, $dimension, $precision]) {
                if (! MeasurementUnit::withTrashed()->whereKey($code)->exists()) {
                    MeasurementUnit::create(compact('code', 'name', 'dimension', 'precision'));
                    $audit->record('measurement_unit.created', 'measurement_unit', $code, source: 'console');
                }
                $this->translate($audit, $code);
            }
        });
    }

    /** Only active languages and unarchived units; an existing or removed translation is left as it is. */
    private function translate(AuditTrail $audit, string $code): void
    {
        if (! MeasurementUnit::query()->whereKey($code)->exists()) {
            return;
        }
        $active = DB::table('locales')->where('is_active', true)->pluck('code')->all();

        foreach (['fa-AF', 'ps-AF'] as $index => $locale) {
            $exists = DB::table('measurement_unit_translations')->where('unit_code', $code)->where('locale_code', $locale)->exists();
            if ($exists || ! in_array($locale, $active, true)) {
                continue;
            }
            [$displayName, $shortLabel] = self::TRANSLATIONS[$code][$index];
            MeasurementUnitTranslation::query()->insert(['unit_code' => $code, 'locale_code' => $locale,
                'display_name' => $displayName, 'short_label' => $shortLabel]);
            $audit->record('measurement_unit_translation.created', 'measurement_unit_translation', $code.':'.$locale, source: 'console');
        }
    }
}
