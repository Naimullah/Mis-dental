<?php

namespace App\Models\Finance;

use App\Enums\ExpenseStatus;
use Database\Factories\Finance\ExpenseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $category_id
 * @property int|null $supplier_id
 * @property int|null $account_id
 * @property int|null $journal_entry_id
 * @property string $expense_no
 * @property string $expense_date
 * @property string $title
 * @property string $currency_code
 * @property string $amount
 * @property string|null $description
 * @property int $created_by
 * @property int|null $approved_by
 * @property ExpenseStatus $status
 */
final class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $attributes = ['status' => 'recorded'];

    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'amount' => 'decimal:4',
            'status' => ExpenseStatus::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): ExpenseFactory
    {
        return ExpenseFactory::new();
    }
}
