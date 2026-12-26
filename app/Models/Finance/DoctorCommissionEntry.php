<?php

namespace App\Models\Finance;

use App\Enums\DoctorCommissionStatus;
use Database\Factories\Finance\DoctorCommissionEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $contract_id
 * @property int $payment_allocation_id
 * @property string $accrued_on
 * @property DoctorCommissionStatus $status
 */
final class DoctorCommissionEntry extends Model
{
    /** @use HasFactory<DoctorCommissionEntryFactory> */
    use HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['status' => DoctorCommissionStatus::class, 'basis_amount' => 'decimal:4',
            'rate_percent' => 'decimal:5', 'earned_amount' => 'decimal:4'];
    }

    protected static function newFactory(): DoctorCommissionEntryFactory
    {
        return DoctorCommissionEntryFactory::new();
    }
}
