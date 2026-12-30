<?php

namespace App\Models\Laboratory;

use App\Enums\LaboratoryPaymentStatus;
use Carbon\CarbonImmutable;
use Database\Factories\Laboratory\LaboratoryPaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $laboratory_invoice_id
 * @property int $financial_account_id
 * @property string $payment_no
 * @property string $amount
 * @property string $currency_code
 * @property CarbonImmutable $paid_at
 * @property LaboratoryPaymentStatus $status
 * @property int|null $journal_entry_id
 * @property string $idempotency_key
 */
final class LaboratoryPayment extends Model
{
    /** @use HasFactory<LaboratoryPaymentFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['idempotency_key'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['financial_account_id' => 'integer', 'amount' => 'decimal:4', 'paid_at' => 'immutable_datetime', 'status' => LaboratoryPaymentStatus::class];
    }

    protected static function newFactory(): LaboratoryPaymentFactory
    {
        return LaboratoryPaymentFactory::new();
    }

    protected static function booted(): void
    {
        self::deleting(fn () => throw new LogicException('Laboratory payments are retained.'));
    }

    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'))
            ->where('laboratory_invoice_id', $this->getRawOriginal('laboratory_invoice_id'));
    }
}
