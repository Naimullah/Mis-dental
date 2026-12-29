<?php

namespace App\Models\Laboratory;

use Database\Factories\Laboratory\LaboratoryCaseToothFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Table 152: one tooth of a laboratory case, keyed by case and tooth. Eloquent's soft deletes need a single key, so
 * removal is the explicit `current` scope over `deleted_at`. Written through LaboratoryCaseTeeth only.
 *
 * @property int $case_id
 * @property int $tooth_id
 * @property int $clinic_id
 * @property string|null $deleted_at
 */
final class LaboratoryCaseTooth extends Model
{
    /** @use HasFactory<LaboratoryCaseToothFactory> */
    use HasFactory;

    protected $table = 'laboratory_case_teeth';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    protected static function booted(): void
    {
        $refuse = static fn (): never => throw new LogicException('Laboratory case teeth are changed by the laboratory case service only.');
        self::updating($refuse);
        self::deleting($refuse);
    }

    protected static function newFactory(): LaboratoryCaseToothFactory
    {
        return LaboratoryCaseToothFactory::new();
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('deleted_at');
    }

    protected function casts(): array
    {
        return ['case_id' => 'integer', 'tooth_id' => 'integer', 'clinic_id' => 'integer'];
    }
}
