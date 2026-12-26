<?php

namespace App\Models\Finance;

use App\Enums\PayrollItemType;
use Database\Factories\Finance\PayrollItemFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Protected: a line changes or is removed only while its payroll is a draft. The amount is
 * pay data and is hidden from serialization.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $payroll_id
 * @property PayrollItemType $item_type
 * @property string|null $description
 * @property string $amount
 * @property int|null $commission_entry_id
 */
#[Hidden(['amount'])]
final class PayrollItem extends Model
{
    /** @use HasFactory<PayrollItemFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['item_type' => PayrollItemType::class, 'amount' => 'decimal:4'];
    }

    protected static function newFactory(): PayrollItemFactory
    {
        return PayrollItemFactory::new();
    }
}
