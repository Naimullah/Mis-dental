<?php

namespace App\Models\Finance;

use App\Models\Clinics\Clinic;
use App\Models\Scopes\HidesRemoved;
use Database\Factories\Finance\InventoryCategoryTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Table 128. The key is category and language, so rows are written by query (see InventoryCategories), not save().
 *
 * @property int $clinic_id
 * @property int $category_id
 * @property string $locale_code
 * @property string $display_name
 * @property string|null $deleted_at
 */
#[ScopedBy([HidesRemoved::class])]
class InventoryCategoryTranslation extends Model
{
    /** @use HasFactory<InventoryCategoryTranslationFactory> */
    use HasFactory;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'category_id';

    protected $fillable = ['clinic_id', 'category_id', 'locale_code', 'display_name'];

    /**
     * Joins a category's translated names to a query that selects from the categories as $categories, and returns
     * the SQL of the name to show: the reader's language, then the clinic's default language, then the category's own.
     *
     * @param  Builder|EloquentBuilder<covariant Model>  $query
     * @param  literal-string  $categories
     * @return literal-string
     */
    public static function joinDisplayName(Builder|EloquentBuilder $query, Clinic $clinic, string $categories): string
    {
        foreach (['category_reader' => app()->getLocale(), 'category_standard' => $clinic->default_locale_code] as $alias => $locale) {
            $query->leftJoin("inventory_category_translations as $alias", fn (JoinClause $join) => $join
                ->on("$alias.category_id", '=', "$categories.id")->on("$alias.clinic_id", '=', "$categories.clinic_id")
                ->where("$alias.locale_code", $locale)->whereNull("$alias.deleted_at"));
        }

        return "COALESCE(category_reader.display_name, category_standard.display_name, $categories.name)";
    }

    protected static function newFactory(): InventoryCategoryTranslationFactory
    {
        return InventoryCategoryTranslationFactory::new();
    }
}
