<?php

namespace App\Models\Inventory;

use App\Models\Clinics\Clinic;
use App\Models\Scopes\HidesRemoved;
use Database\Factories\Inventory\InventoryItemTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Table 130. The key is item and language, so rows are written by query (see InventoryItems), not save().
 *
 * @property int $clinic_id
 * @property int $item_id
 * @property string $locale_code
 * @property string $display_name
 * @property string|null $description
 * @property string|null $deleted_at
 */
#[ScopedBy([HidesRemoved::class])]
class InventoryItemTranslation extends Model
{
    /** @use HasFactory<InventoryItemTranslationFactory> */
    use HasFactory;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'item_id';

    protected $fillable = ['clinic_id', 'item_id', 'locale_code', 'display_name', 'description'];

    protected function setKeysForSelectQuery($query)
    {
        foreach (['clinic_id', 'item_id', 'locale_code'] as $key) {
            $query->where($key, $this->getRawOriginal($key));
        }

        return $query;
    }

    protected function setKeysForSaveQuery($query)
    {
        return $this->setKeysForSelectQuery($query);
    }

    public const DESCRIPTION = 'COALESCE(item_reader.description, item_standard.description)';

    /**
     * @param  Builder|EloquentBuilder<covariant Model>  $query
     * @param  literal-string  $items
     * @return literal-string
     */
    public static function joinDisplayName(Builder|EloquentBuilder $query, Clinic $clinic, string $items, bool $canView): string
    {
        if (! $canView) {
            return "$items.name";
        }

        foreach (['item_reader' => app()->getLocale(), 'item_standard' => $clinic->default_locale_code] as $alias => $locale) {
            $query->leftJoin("inventory_item_translations as $alias", fn (JoinClause $join) => $join
                ->on("$alias.item_id", '=', "$items.id")->on("$alias.clinic_id", '=', "$items.clinic_id")
                ->where("$alias.locale_code", $locale)->whereNull("$alias.deleted_at"));
        }

        return "COALESCE(item_reader.display_name, item_standard.display_name, $items.name)";
    }

    protected static function newFactory(): InventoryItemTranslationFactory
    {
        return InventoryItemTranslationFactory::new();
    }
}
