<?php

namespace App\Models\Laboratory;

use App\Enums\DentalLaboratoryStatus;
use Database\Factories\Laboratory\DentalLaboratoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Table 146: a clinic's dental laboratory. Written through DentalLaboratories; archived, never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property string $code
 * @property string $name
 * @property int|null $supplier_id
 * @property string $country_code
 * @property DentalLaboratoryStatus $status
 */
final class DentalLaboratory extends Model
{
    /** @use HasFactory<DentalLaboratoryFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['name', 'supplier_id', 'country_code', 'phone_e164', 'email', 'contact_name', 'address_text', 'notes'];

    protected $hidden = ['phone_e164', 'email'];

    protected $attributes = ['status' => 'active'];

    protected static function newFactory(): DentalLaboratoryFactory
    {
        return DentalLaboratoryFactory::new();
    }

    protected function casts(): array
    {
        return ['status' => DentalLaboratoryStatus::class, 'clinic_id' => 'integer', 'supplier_id' => 'integer'];
    }

    // Keep the clinic predicate on Eloquent updates, including soft deletion and restore.
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);
        $query->where('clinic_id', $this->getRawOriginal('clinic_id'));

        return $query;
    }
}
