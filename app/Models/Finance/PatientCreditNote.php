<?php

namespace App\Models\Finance;

use App\Enums\PatientCreditNoteStatus;
use Brick\Math\BigDecimal;
use Database\Factories\Finance\PatientCreditNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A credit against an issued patient invoice. Nothing is mass assignable: the service sets every value. The reason is
 * sensitive and hidden unless a caller asks for it. Credit notes are never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int $invoice_id
 * @property string $credit_note_no
 * @property string $amount
 * @property string $currency_code
 * @property string|null $reason
 * @property PatientCreditNoteStatus $status
 * @property int $created_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class PatientCreditNote extends Model
{
    /** @use HasFactory<PatientCreditNoteFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    protected $hidden = ['reason'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Credit notes are never deleted.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => PatientCreditNoteStatus::class, 'amount' => 'decimal:4', 'approved_at' => 'datetime',
            'posted_at' => 'datetime', 'cancelled_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * The exact sum of one invoice's credit notes in these states. Added in PHP: SQLite sums money as binary fractions.
     *
     * @param  list<PatientCreditNoteStatus>  $states
     */
    public static function total(int $clinicId, int $invoiceId, array $states, ?int $except = null): BigDecimal
    {
        $amounts = DB::table('patient_credit_notes')->where('clinic_id', $clinicId)->where('invoice_id', $invoiceId)
            ->whereIn('status', array_map(fn (PatientCreditNoteStatus $state) => $state->value, $states))
            ->when($except !== null, fn ($query) => $query->where('id', '<>', $except))
            ->selectRaw('CAST(amount AS TEXT) AS amount')->pluck('amount');

        return $amounts->reduce(fn (BigDecimal $sum, $amount) => $sum->plus((string) $amount), BigDecimal::zero());
    }
}
