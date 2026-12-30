<?php

namespace App\Models\Inventory;

use App\Enums\TreatmentMaterialUsageStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Database\Factories\Inventory\TreatmentMaterialUsageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $session_id
 * @property int|null $procedure_id
 * @property int $item_id
 * @property int|null $lot_id
 * @property int $stock_location_id
 * @property string $quantity_base
 * @property string $unit_cost_snapshot
 * @property CarbonImmutable|null $posted_at
 * @property TreatmentMaterialUsageStatus $status
 */
final class TreatmentMaterialUsage extends Model
{
    /** @use HasFactory<TreatmentMaterialUsageFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['procedure_id', 'item_id', 'lot_id', 'stock_location_id', 'quantity_base', 'unit_cost_snapshot'];

    protected $attributes = ['status' => 'draft'];

    protected static function newFactory(): TreatmentMaterialUsageFactory
    {
        return TreatmentMaterialUsageFactory::new();
    }

    protected function casts(): array
    {
        return [
            'procedure_id' => 'integer', 'item_id' => 'integer', 'stock_location_id' => 'integer', 'lot_id' => 'integer',
            'quantity_base' => 'decimal:4', 'unit_cost_snapshot' => 'decimal:4',
            'posted_at' => 'immutable_datetime', 'status' => TreatmentMaterialUsageStatus::class,
        ];
    }

    /** @param int<0,max> $places */
    public function total(int $places): string
    {
        return (string) BigDecimal::of($this->quantity_base)->multipliedBy($this->unit_cost_snapshot)
            ->toScale($places, RoundingMode::HalfUp);
    }

    protected function setKeysForSaveQuery($query)
    {
        parent::setKeysForSaveQuery($query);

        return $query->where('clinic_id', $this->getRawOriginal('clinic_id'))->where('session_id', $this->getRawOriginal('session_id'));
    }
}
