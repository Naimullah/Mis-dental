<?php

namespace App\Models\Finance;

use App\Enums\InvoiceStatus;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One state change of an invoice. Written once by the service; never changed or deleted. The void reason is sensitive.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $invoice_id
 * @property InvoiceStatus|null $from_status
 * @property InvoiceStatus $to_status
 * @property int $actor_id
 * @property Carbon $occurred_at
 * @property string|null $reason
 */
#[Hidden(['reason'])]
class InvoiceEvent extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw new LogicException('Invoice events are retained as written.');
        };
        static::updating($refuse);
        static::deleting($refuse);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['from_status' => InvoiceStatus::class, 'to_status' => InvoiceStatus::class, 'occurred_at' => 'datetime'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
