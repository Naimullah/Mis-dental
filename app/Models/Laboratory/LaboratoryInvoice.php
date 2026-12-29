<?php

namespace App\Models\Laboratory;

use App\Enums\LaboratoryInvoiceStatus;
use Database\Factories\Laboratory\LaboratoryInvoiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Table 151: a bill from a dental laboratory. Written through LaboratoryInvoices; voided, never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $laboratory_id
 * @property string $invoice_no
 * @property string $issued_on
 * @property string $currency_code
 * @property string $total_amount
 * @property LaboratoryInvoiceStatus $status
 * @property int $created_by
 * @property int|null $approved_by
 */
final class LaboratoryInvoice extends Model
{
    /** @use HasFactory<LaboratoryInvoiceFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['laboratory_id', 'invoice_no', 'issued_on', 'currency_code', 'total_amount'];

    protected $attributes = ['status' => 'draft'];

    protected static function newFactory(): LaboratoryInvoiceFactory
    {
        return LaboratoryInvoiceFactory::new();
    }

    protected static function booted(): void
    {
        self::deleting(fn () => throw new LogicException('Laboratory invoices are retained.'));
    }

    protected function casts(): array
    {
        return ['status' => LaboratoryInvoiceStatus::class, 'total_amount' => 'decimal:4', 'clinic_id' => 'integer',
            'laboratory_id' => 'integer', 'created_by' => 'integer', 'approved_by' => 'integer'];
    }

    // Keep the clinic predicate on Eloquent updates.
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);
        $query->where('clinic_id', $this->getRawOriginal('clinic_id'));

        return $query;
    }
}
