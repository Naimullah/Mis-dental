<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Clinic translations are keyed by clinic and locale. */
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
