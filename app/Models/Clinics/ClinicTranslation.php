<?php

namespace App\Models\Clinics;

use App\Models\Localization\Locale;
use App\Models\Scopes\HidesRemoved;
use Database\Factories\Clinics\ClinicTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Clinic translations are keyed by clinic and locale.
 *
 * @property int $clinic_id
 * @property string $locale_code
 * @property string $display_name
 * @property string|null $public_description
 * @property Carbon|null $deleted_at
 */
#[ScopedBy([HidesRemoved::class])]
class ClinicTranslation extends Model
{
    /** @use HasFactory<ClinicTranslationFactory> */
    use HasFactory;

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code');
    }
}
