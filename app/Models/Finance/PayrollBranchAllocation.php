<?php

namespace App\Models\Finance;

use Database\Factories\Finance\PayrollBranchAllocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 136. Written only through PayrollBranchAllocations; frozen once the payroll leaves draft.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $payroll_id
 * @property int $branch_id
 * @property string $share_percent
 */
final class PayrollBranchAllocation extends Model
{
    /** @use HasFactory<PayrollBranchAllocationFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['payroll_id' => 'integer', 'branch_id' => 'integer', 'share_percent' => 'decimal:5'];
    }

    protected static function newFactory(): PayrollBranchAllocationFactory
    {
        return PayrollBranchAllocationFactory::new();
    }
}
