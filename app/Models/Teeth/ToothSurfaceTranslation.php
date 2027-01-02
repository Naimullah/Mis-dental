<?php

namespace App\Models\Teeth;

use App\Models\Scopes\HidesRemoved;
use Database\Factories\Teeth\ToothSurfaceTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[ScopedBy([HidesRemoved::class])]
final class ToothSurfaceTranslation extends Model
{
    /** @use HasFactory<ToothSurfaceTranslationFactory> */
    use HasFactory;

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;
}
