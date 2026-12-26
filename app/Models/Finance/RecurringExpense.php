<?php

namespace App\Models\Finance;

use App\Enums\RecurringFrequency;
use Database\Factories\Finance\RecurringExpenseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A template of an expected expense, not a paid one. The two dates stay plain Y-m-d strings.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int|null $branch_id
 * @property int $category_id
 * @property string $title
 * @property string $expected_amount
 * @property string $currency_code
 * @property RecurringFrequency $frequency
 * @property string $starts_on
 * @property string $next_due_on
 * @property bool $is_active
 * @property Carbon|null $deleted_at
 */
final class RecurringExpense extends Model
{
    /** @use HasFactory<RecurringExpenseFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['branch_id', 'category_id', 'title', 'expected_amount', 'currency_code', 'frequency', 'starts_on', 'next_due_on', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'category_id' => 'integer',
            'expected_amount' => 'decimal:4',
            'frequency' => RecurringFrequency::class,
            'is_active' => 'boolean',
        ];
    }

    protected static function newFactory(): RecurringExpenseFactory
    {
        return RecurringExpenseFactory::new();
    }
}
