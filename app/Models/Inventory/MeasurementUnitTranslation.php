<?php

namespace App\Models\Inventory;

use App\Models\Scopes\HidesRemoved;
use Database\Factories\Inventory\MeasurementUnitTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Table 129. The key is unit and language, so rows are written by query (see MeasurementUnits), not save().
 *
 * @property string $unit_code
 * @property string $locale_code
 * @property string $display_name
 * @property string $short_label
 * @property string|null $deleted_at
 */
#[ScopedBy([HidesRemoved::class])]
class MeasurementUnitTranslation extends Model
{
    /** @use HasFactory<MeasurementUnitTranslationFactory> */
    use HasFactory;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'unit_code';

    protected $keyType = 'string';

    protected $fillable = ['unit_code', 'locale_code', 'display_name', 'short_label'];

    /**
     * Joins the reader's translation to a query that selects from the units as $units, and returns the SQL of the
     * name to show: that translation, else the unit's own name. Units are shared, so no clinic's default is used.
     *
     * @param  Builder|EloquentBuilder<covariant Model>  $query
     * @param  literal-string  $units
     * @return literal-string
     */
    public static function joinDisplayName(Builder|EloquentBuilder $query, string $units): string
    {
        $alias = $units.'_translation';
        $locale = app()->getLocale();
        $query->leftJoin("measurement_unit_translations as $alias", fn (JoinClause $join) => $join
            ->on("$alias.unit_code", '=', "$units.code")->where("$alias.locale_code", $locale)->whereNull("$alias.deleted_at"));

        return 'COALESCE('.$alias.'.display_name, '.$units.'.name)';
    }

    protected static function newFactory(): MeasurementUnitTranslationFactory
    {
        return MeasurementUnitTranslationFactory::new();
    }
}
