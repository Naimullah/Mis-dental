<?php

namespace App\Models\Finance;

use App\Enums\PatientRefundStatus;
use Brick\Math\BigDecimal;
use Database\Factories\Finance\PatientRefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Money returned from a posted patient payment. Nothing is mass assignable: the service sets every value. The reason is
 * sensitive; it and the idempotency key are hidden unless a caller asks for them. Refunds are never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $patient_id
 * @property int $payment_id
 * @property int|null $invoice_id
 * @property int $financial_account_id
 * @property string $refund_no
 * @property string $amount
 * @property string $currency_code
 * @property PatientRefundStatus $status
 * @property string $reason
 * @property int $requested_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $paid_by
 * @property Carbon|null $refunded_at
 * @property int|null $rejected_by
 * @property Carbon|null $rejected_at
 * @property string $idempotency_key
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class PatientRefund extends Model
{
    /** @use HasFactory<PatientRefundFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    protected $hidden = ['reason', 'idempotency_key'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Refunds are never deleted.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => PatientRefundStatus::class, 'amount' => 'decimal:4', 'approved_at' => 'datetime',
            'refunded_at' => 'datetime', 'rejected_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    /**
     * The exact sum of the refunds that are not rejected and match the filter. A null `invoice_id` filter means refunds of
     * unallocated money. Added in PHP: SQLite sums money as binary fractions.
     *
     * @param  array<string, int|null>  $where
     */
    public static function live(int $clinicId, array $where, ?int $except = null): BigDecimal
    {
        $amounts = DB::table('patient_refunds')->where('clinic_id', $clinicId)->where($where)
            ->where('status', '<>', PatientRefundStatus::Rejected->value)
            ->when($except !== null, fn ($query) => $query->where('id', '<>', $except))
            ->selectRaw('CAST(amount AS TEXT) AS amount')->pluck('amount');

        return $amounts->reduce(fn (BigDecimal $sum, $amount) => $sum->plus((string) $amount), BigDecimal::zero());
    }
}
