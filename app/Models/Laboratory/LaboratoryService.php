<?php

namespace App\Models\Laboratory;

use Database\Factories\Laboratory\LaboratoryServiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Table 147: a service a dental laboratory offers, priced as the laboratory charges the clinic.
 * Written through LaboratoryServices; archived, never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $laboratory_id
 * @property string $code
 * @property string $name
 * @property string $default_price
 * @property string $currency_code
 * @property bool $is_active
 */
final class LaboratoryService extends Model
{
    /** @use HasFactory<LaboratoryServiceFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $table = 'laboratory_service_catalog';

    protected $fillable = ['name', 'default_price', 'currency_code'];

    protected $attributes = ['is_active' => true];

    protected static function newFactory(): LaboratoryServiceFactory
    {
        return LaboratoryServiceFactory::new();
    }

    protected function casts(): array
    {
        return ['default_price' => 'decimal:4', 'is_active' => 'boolean', 'clinic_id' => 'integer', 'laboratory_id' => 'integer'];
    }

    // Keep the clinic predicate on Eloquent updates, including soft deletion and restore.
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);
        $query->where('clinic_id', $this->getRawOriginal('clinic_id'));

        return $query;
    }
}
