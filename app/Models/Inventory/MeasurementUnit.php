<?php

namespace App\Models\Inventory;

use Database\Factories\Inventory\MeasurementUnitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Table 122, shared by every clinic. Written only through MeasurementUnits; archived, never deleted.
 *
 * @property string $code
 * @property string $name
 * @property string $dimension
 * @property int $precision
 * @property Carbon|null $deleted_at
 */
class MeasurementUnit extends Model
{
    /** @use HasFactory<MeasurementUnitFactory> */
    use HasFactory, SoftDeletes;

    public const CODE_PATTERN = '/\A[a-z][a-z0-9_]{0,39}\z/';

    public const MAX_PRECISION = 6;

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['code', 'name', 'dimension', 'precision'];

    protected static function newFactory(): MeasurementUnitFactory
    {
        return MeasurementUnitFactory::new();
    }

    protected function casts(): array
    {
        return ['precision' => 'integer'];
    }
}
