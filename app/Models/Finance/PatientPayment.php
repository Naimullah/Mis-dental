<?php

namespace App\Models\Finance;

use App\Enums\PatientPaymentStatus;
use Database\Factories\Finance\PatientPaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A payment received from a patient at a branch. Pending until posted, then reversed at most once; never deleted. The
 * reversal reason and idempotency key are hidden from output.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $patient_id
 * @property int $collected_at_branch_id
 * @property string $receipt_no
 * @property int $financial_account_id
 * @property string $amount
 * @property string $currency_code
 * @property string $payment_method
 * @property string|null $external_reference
 * @property string $paid_at
 * @property PatientPaymentStatus|null $status A new, unsaved payment has none yet.
 * @property int|null $received_by
 * @property string|null $reversed_at
 * @property string|null $reversal_reason
 * @property string $idempotency_key
 */
class PatientPayment extends Model
{
    /** @use HasFactory<PatientPaymentFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $hidden = ['reversal_reason', 'idempotency_key'];

    protected $casts = ['status' => PatientPaymentStatus::class, 'amount' => 'decimal:4'];
}
