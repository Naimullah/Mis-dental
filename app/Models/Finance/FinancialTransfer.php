<?php

namespace App\Models\Finance;

use App\Enums\FinancialTransferStatus;
use Database\Factories\Finance\FinancialTransferFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 144. Protected: written only through FinancialTransfers and never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property string $transfer_no
 * @property int $from_account_id
 * @property int $to_account_id
 * @property string $from_amount
 * @property string $from_currency_code
 * @property string $to_amount
 * @property string $to_currency_code
 * @property string $exchange_rate_snapshot
 * @property int|null $journal_entry_id
 * @property FinancialTransferStatus $status
 * @property string $transferred_at
 * @property string $idempotency_key
 */
final class FinancialTransfer extends Model
{
    /** @use HasFactory<FinancialTransferFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return [
            'from_account_id' => 'integer',
            'to_account_id' => 'integer',
            'from_amount' => 'decimal:4',
            'to_amount' => 'decimal:4',
            'exchange_rate_snapshot' => 'decimal:10',
            'status' => FinancialTransferStatus::class,
        ];
    }

    protected static function newFactory(): FinancialTransferFactory
    {
        return FinancialTransferFactory::new();
    }
}
