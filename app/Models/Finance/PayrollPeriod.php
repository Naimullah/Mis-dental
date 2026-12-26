<?php

namespace App\Models\Finance;

use App\Enums\PayrollPeriodStatus;
use App\Models\LegalEntities\ClinicLegalEntity;
use Database\Factories\Finance\PayrollPeriodFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * The three dates stay plain Y-m-d strings, so no time part can reach the date comparisons.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $legal_entity_id
 * @property string $start_date
 * @property string $end_date
 * @property string $payment_due_on
 * @property PayrollPeriodStatus $status
 * @property Carbon|null $deleted_at
 */
final class PayrollPeriod extends Model
{
    /** @use HasFactory<PayrollPeriodFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['legal_entity_id', 'start_date', 'end_date', 'payment_due_on'];

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return ['status' => PayrollPeriodStatus::class];
    }

    /** @return BelongsTo<ClinicLegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(ClinicLegalEntity::class, 'legal_entity_id');
    }

    protected static function newFactory(): PayrollPeriodFactory
    {
        return PayrollPeriodFactory::new();
    }
}
