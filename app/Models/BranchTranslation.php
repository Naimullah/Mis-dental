<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** T02.07 branch translations are keyed by branch and locale. */
class BranchTranslation extends Model
{
    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code');
    }
}
