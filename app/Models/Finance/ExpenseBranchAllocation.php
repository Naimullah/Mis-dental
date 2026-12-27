<?php

namespace App\Models\Finance;

use Database\Factories\Finance\ExpenseBranchAllocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 142. Written only through ExpenseBranchAllocations; frozen once the expense leaves recorded.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $expense_id
 * @property int $branch_id
 * @property string $share_percent
 */
final class ExpenseBranchAllocation extends Model
{
    /** @use HasFactory<ExpenseBranchAllocationFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['expense_id' => 'integer', 'branch_id' => 'integer', 'share_percent' => 'decimal:5'];
    }

    protected static function newFactory(): ExpenseBranchAllocationFactory
    {
        return ExpenseBranchAllocationFactory::new();
    }
}
