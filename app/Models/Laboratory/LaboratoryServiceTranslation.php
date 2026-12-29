<?php

namespace App\Models\Laboratory;

use App\Models\Clinics\Clinic;
use App\Models\Scopes\HidesRemoved;
use Database\Factories\Laboratory\LaboratoryServiceTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * Table 154. The key is service and language, so rows are written by query (see LaboratoryServiceTranslations).
 *
 * @property int $clinic_id
 * @property int $lab_service_id
 * @property string $locale_code
 * @property string $display_name
 * @property string|null $description
 * @property string|null $deleted_at
 */
#[ScopedBy([HidesRemoved::class])]
final class LaboratoryServiceTranslation extends Model
{
    /** @use HasFactory<LaboratoryServiceTranslationFactory> */
    use HasFactory;

    public const DESCRIPTION = 'COALESCE(service_reader.description, service_standard.description)';

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'lab_service_id';

    protected $fillable = ['clinic_id', 'lab_service_id', 'locale_code', 'display_name', 'description'];

    protected function setKeysForSelectQuery($query)
    {
        foreach (['clinic_id', 'lab_service_id', 'locale_code'] as $key) {
            $query->where($key, $this->getRawOriginal($key));
        }

        return $query;
    }

    protected function setKeysForSaveQuery($query)
    {
        return $this->setKeysForSelectQuery($query);
    }

    /**
     * The reader's language, then the clinic's default, then the service's own name.
     *
     * @param  Builder|EloquentBuilder<covariant Model>  $query
     * @param  literal-string  $services
     * @return literal-string
     */
    public static function joinDisplayName(Builder|EloquentBuilder $query, Clinic $clinic, string $services): string
    {
        foreach (['service_reader' => app()->getLocale(), 'service_standard' => $clinic->default_locale_code] as $alias => $locale) {
            $query->leftJoin("laboratory_service_translations as $alias", fn (JoinClause $join) => $join
                ->on("$alias.lab_service_id", '=', "$services.id")->on("$alias.clinic_id", '=', "$services.clinic_id")
                ->where("$alias.locale_code", $locale)->whereNull("$alias.deleted_at"));
        }

        return "COALESCE(service_reader.display_name, service_standard.display_name, $services.name)";
    }

    protected static function newFactory(): LaboratoryServiceTranslationFactory
    {
        return LaboratoryServiceTranslationFactory::new();
    }
}
