<?php

namespace App\Models\Finance;

use App\Enums\ExpensePaymentStatus;
use Database\Factories\Finance\ExpensePaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 141. Protected: written only through ExpensePayments and never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $expense_id
 * @property int $financial_account_id
 * @property string $amount
 * @property string $currency_code
 * @property ExpensePaymentStatus $status
 * @property string $paid_at
 * @property int|null $journal_entry_id
 * @property string $idempotency_key
 */
final class ExpensePayment extends Model
{
    /** @use HasFactory<ExpensePaymentFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return [
            'expense_id' => 'integer',
            'financial_account_id' => 'integer',
            'amount' => 'decimal:4',
            'status' => ExpensePaymentStatus::class,
        ];
    }

    protected static function newFactory(): ExpensePaymentFactory
    {
        return ExpensePaymentFactory::new();
    }
}
