<?php

namespace App\Models\Finance;

use App\Models\TaxCodes\TaxCode;
use App\Models\TreatmentPlans\SessionProcedure;
use App\Models\Users\User;
use Database\Factories\Finance\InvoiceItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One line of an invoice. Nothing is mass assignable: the service sets every value and computes the tax and total. The
 * database allows changes and removal only while the invoice is a draft. Times are UTC text, set by the service.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $invoice_id
 * @property int|null $procedure_id
 * @property string $description_snapshot
 * @property string $quantity
 * @property string $unit_price_snapshot
 * @property string $line_discount_snapshot
 * @property int|null $tax_code_id
 * @property string $tax_amount_snapshot
 * @property string $line_total_snapshot
 * @property int $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class InvoiceItem extends Model
{
    /** @use HasFactory<InvoiceItemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_price_snapshot' => 'decimal:4', 'line_discount_snapshot' => 'decimal:4',
            'tax_amount_snapshot' => 'decimal:4', 'line_total_snapshot' => 'decimal:4', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<SessionProcedure, $this> */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(SessionProcedure::class, 'procedure_id');
    }

    /** @return HasMany<InvoiceItemTooth, $this> Teeth of a manual line; a procedure line's teeth are the procedure's. */
    public function teeth(): HasMany
    {
        return $this->hasMany(InvoiceItemTooth::class, 'invoice_item_id')->orderBy('tooth_id');
    }

    /** @return BelongsTo<TaxCode, $this> */
    public function taxCode(): BelongsTo
    {
        return $this->belongsTo(TaxCode::class, 'tax_code_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
