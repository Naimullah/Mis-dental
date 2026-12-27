<?php

namespace App\Models\Laboratory;

use Database\Factories\Laboratory\LaboratoryCaseItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Table 149: one line of a laboratory case. The cost is what the laboratory charges the clinic, copied onto the line.
 * Written through LaboratoryCaseItems; removed, never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $case_id
 * @property int $lab_service_id
 * @property string|null $description
 * @property string $quantity
 * @property string $quoted_unit_cost
 * @property string $currency_code
 */
final class LaboratoryCaseItem extends Model
{
    /** @use HasFactory<LaboratoryCaseItemFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['lab_service_id', 'description', 'quantity', 'quoted_unit_cost', 'currency_code'];

    protected static function newFactory(): LaboratoryCaseItemFactory
    {
        return LaboratoryCaseItemFactory::new();
    }

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'quoted_unit_cost' => 'decimal:4', 'clinic_id' => 'integer', 'case_id' => 'integer', 'lab_service_id' => 'integer'];
    }

    // Keep the clinic predicate on Eloquent updates, including removal and restore.
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);
        $query->where('clinic_id', $this->getRawOriginal('clinic_id'));

        return $query;
    }
}
