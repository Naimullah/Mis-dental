<?php

namespace App\Models\Laboratory;

use Database\Factories\Laboratory\LaboratoryInvoiceItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 153: one charged case on a laboratory bill. Written through LaboratoryInvoiceItems; only a draft bill's lines
 * can change or be deleted, which the database enforces.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $laboratory_invoice_id
 * @property int $case_id
 * @property string|null $description
 * @property string $quantity
 * @property string $unit_cost
 * @property string $line_total
 */
final class LaboratoryInvoiceItem extends Model
{
    /** @use HasFactory<LaboratoryInvoiceItemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['case_id', 'description', 'quantity', 'unit_cost'];

    protected static function newFactory(): LaboratoryInvoiceItemFactory
    {
        return LaboratoryInvoiceItemFactory::new();
    }

    protected function casts(): array
    {
        return ['clinic_id' => 'integer', 'laboratory_invoice_id' => 'integer', 'case_id' => 'integer',
            'quantity' => 'decimal:4', 'unit_cost' => 'decimal:4', 'line_total' => 'decimal:4'];
    }

    // Keep the clinic predicate on Eloquent updates and deletes.
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);
        $query->where('clinic_id', $this->getRawOriginal('clinic_id'));

        return $query;
    }
}
