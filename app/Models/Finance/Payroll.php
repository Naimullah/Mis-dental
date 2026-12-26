<?php

namespace App\Models\Finance;

use App\Enums\PayrollStatus;
use Database\Factories\Finance\PayrollFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Protected: rows are never deleted. Amounts are pay data and are hidden from serialization.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $period_id
 * @property int $employee_id
 * @property string $currency_code
 * @property PayrollStatus $status
 * @property string $gross_snapshot
 * @property string $deduction_snapshot
 * @property string $net_snapshot
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int $prepared_by
 */
#[Hidden(['gross_snapshot', 'deduction_snapshot', 'net_snapshot'])]
final class Payroll extends Model
{
    /** @use HasFactory<PayrollFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'status' => PayrollStatus::class,
            'gross_snapshot' => 'decimal:4',
            'deduction_snapshot' => 'decimal:4',
            'net_snapshot' => 'decimal:4',
            'approved_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): PayrollFactory
    {
        return PayrollFactory::new();
    }
}
