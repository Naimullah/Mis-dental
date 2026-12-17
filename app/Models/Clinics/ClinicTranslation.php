<?php

namespace App\Models\Clinics;

use App\Models\Localization\Locale;
use App\Models\Scopes\HidesRemoved;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Clinic translations are keyed by clinic and locale. */
#[ScopedBy([HidesRemoved::class])]
class ClinicTranslation extends Model
{
    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code');
    }
}
