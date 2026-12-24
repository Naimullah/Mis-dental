<?php

namespace App\Models\Finance;

use App\Enums\AccountingPeriodStatus;
use App\Models\LegalEntities\ClinicLegalEntity;
use Database\Factories\Finance\AccountingPeriodFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $legal_entity_id
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property AccountingPeriodStatus $status
 * @property int|null $closed_by
 * @property Carbon|null $closed_at
 * @property Carbon|null $deleted_at
 */
final class AccountingPeriod extends Model
{
    /** @use HasFactory<AccountingPeriodFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['legal_entity_id', 'starts_on', 'ends_on'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date:Y-m-d',
            'ends_on' => 'date:Y-m-d',
            'closed_at' => 'immutable_datetime',
            'status' => AccountingPeriodStatus::class,
        ];
    }

    /** @return BelongsTo<ClinicLegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(ClinicLegalEntity::class, 'legal_entity_id');
    }

    protected static function newFactory(): AccountingPeriodFactory
    {
        return AccountingPeriodFactory::new();
    }
}
