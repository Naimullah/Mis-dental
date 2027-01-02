<?php

namespace App\Models\Teeth;

use Database\Factories\Teeth\ToothSurfaceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 */
final class ToothSurface extends Model
{
    /** @use HasFactory<ToothSurfaceFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @return HasMany<ToothSurfaceTranslation,$this> */
    public function translations(): HasMany
    {
        return $this->hasMany(ToothSurfaceTranslation::class, 'surface_id');
    }
}
