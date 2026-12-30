<?php

namespace App\Models\Inventory;

use App\Enums\SupplierInvoiceStatus;
use Database\Factories\Inventory\SupplierInvoiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Table 165: a bill from a supplier. Written through SupplierInvoices; voided, never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $supplier_id
 * @property string $supplier_invoice_no
 * @property string $invoice_date
 * @property string $currency_code
 * @property string $total_amount
 * @property SupplierInvoiceStatus $status
 * @property int $created_by
 * @property int|null $approved_by
 */
final class SupplierInvoice extends Model
{
    /** @use HasFactory<SupplierInvoiceFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['supplier_id', 'supplier_invoice_no', 'invoice_date', 'currency_code', 'total_amount'];

    protected $attributes = ['status' => 'draft'];

    protected static function newFactory(): SupplierInvoiceFactory
    {
        return SupplierInvoiceFactory::new();
    }

    protected static function booted(): void
    {
        self::deleting(fn () => throw new LogicException('Supplier invoices are retained.'));
    }

    protected function casts(): array
    {
        return ['status' => SupplierInvoiceStatus::class, 'total_amount' => 'decimal:4', 'clinic_id' => 'integer',
            'supplier_id' => 'integer', 'created_by' => 'integer', 'approved_by' => 'integer'];
    }

    // Keep the clinic predicate on Eloquent updates.
    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);
        $query->where('clinic_id', $this->getRawOriginal('clinic_id'));

        return $query;
    }
}
