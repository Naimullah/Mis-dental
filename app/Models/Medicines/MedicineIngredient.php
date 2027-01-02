<?php

namespace App\Models\Medicines;

use Database\Factories\Medicines\MedicineIngredientFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\Pivot;

final class MedicineIngredient extends Pivot
{
    /** @use HasFactory<MedicineIngredientFactory> */
    use HasFactory;

    protected $table = 'medicine_ingredients';
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    /** @param Builder<self> $query */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('medicine_ingredients.deleted_at');
    }

    /** @param Builder<self> $query */
    public function scopeRemoved(Builder $query): void
    {
        $query->whereNotNull('medicine_ingredients.deleted_at');
    }
}
