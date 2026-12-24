<?php

namespace Database\Seeders\Reference;

use App\Models\Inventory\MeasurementUnit;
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

    public function run(AuditTrail $audit): void
    {
        DB::transaction(function () use ($audit): void {
            foreach (self::UNITS as $code => [$name, $dimension, $precision]) {
                if (MeasurementUnit::withTrashed()->whereKey($code)->exists()) {
                    continue;
                }
                MeasurementUnit::create(compact('code', 'name', 'dimension', 'precision'));
                $audit->record('measurement_unit.created', 'measurement_unit', $code, source: 'console');
            }
        });
    }
}
