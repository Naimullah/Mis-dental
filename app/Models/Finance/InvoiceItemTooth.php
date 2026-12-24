<?php

namespace App\Models\Finance;

use App\Models\Teeth\Tooth;
use App\Models\Users\User;
use Database\Factories\Finance\InvoiceItemToothFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One tooth a manual invoice line covers. Keyed by line and tooth (no single id). Links are only added or removed by the
 * invoice line services, with the query builder, while the invoice is a draft: this model refuses updates and deletes,
 * and the database refuses them once the invoice is issued or voided.
 *
 * @property int $invoice_item_id
 * @property int $tooth_id
 * @property int $clinic_id
 * @property int $created_by
 * @property Carbon $created_at
 */
class InvoiceItemTooth extends Model
{
    /** @use HasFactory<InvoiceItemToothFactory> */
    use HasFactory;

    protected $table = 'invoice_item_teeth';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw new LogicException('Invoice line teeth are added and removed by the invoice line services only.');
        };
        static::updating($refuse);
        static::deleting($refuse);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<InvoiceItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class, 'invoice_item_id');
    }

    /** @return BelongsTo<Tooth, $this> */
    public function tooth(): BelongsTo
    {
        return $this->belongsTo(Tooth::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
