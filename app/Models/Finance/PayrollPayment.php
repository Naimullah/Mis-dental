<?php

namespace App\Models\Finance;

use App\Enums\PayrollPaymentStatus;
use Database\Factories\Finance\PayrollPaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 138. Protected: written only through PayrollPayments and never deleted. The amount is
 * read as text so that no digit is lost.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $payroll_id
 * @property int $financial_account_id
 * @property string $payment_no
 * @property bool $amount_specified
 * @property string $amount
 * @property string $currency_code
 * @property PayrollPaymentStatus $status
 * @property string $paid_at
 * @property int|null $journal_entry_id
 * @property string $idempotency_key
 */
final class PayrollPayment extends Model
{
    /** @use HasFactory<PayrollPaymentFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return [
            'payroll_id' => 'integer',
            'financial_account_id' => 'integer',
            'amount' => 'string',
            'amount_specified' => 'boolean',
            'status' => PayrollPaymentStatus::class,
        ];
    }

    protected static function newFactory(): PayrollPaymentFactory
    {
        return PayrollPaymentFactory::new();
    }
}
