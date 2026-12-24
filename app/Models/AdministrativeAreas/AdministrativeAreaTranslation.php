<?php

namespace App\Models\AdministrativeAreas;

use App\Models\Localization\Locale;
use App\Models\Scopes\HidesRemoved;
use Database\Factories\AdministrativeAreas\AdministrativeAreaTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** P01.06 read model; writes go through AdministrativeAreaTranslationService (composite key). */
#[ScopedBy([HidesRemoved::class])]
class AdministrativeAreaTranslation extends Model
{
    /** @use HasFactory<AdministrativeAreaTranslationFactory> */
    use HasFactory;

    protected $casts = ['deleted_at' => 'immutable_datetime'];

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code', 'code');
    }

    protected $table = 'administrative_area_translations';

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $guarded = ['*'];

    /** @return BelongsTo<AdministrativeArea, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(AdministrativeArea::class, 'area_id');
    }
}
