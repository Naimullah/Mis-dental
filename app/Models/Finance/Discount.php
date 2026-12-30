<?php

namespace App\Models\Finance;

use App\Enums\DiscountStatus;
use App\Enums\DiscountType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * An invoice-level discount. Nothing is mass assignable: the service sets every value. The reason is sensitive and is
 * hidden unless a caller asks for it. SoftDeletes is the archive; no row is ever deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $invoice_id
 * @property DiscountType $discount_type
 * @property string $discount_value
 * @property string $applied_amount_snapshot
 * @property string|null $reason
 * @property DiscountStatus $status
 * @property int $requested_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Discount extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    protected $hidden = ['reason'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['discount_type' => DiscountType::class, 'status' => DiscountStatus::class, 'discount_value' => 'decimal:4',
            'applied_amount_snapshot' => 'decimal:4', 'approved_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
