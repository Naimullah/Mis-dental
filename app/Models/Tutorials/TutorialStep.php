<?php

namespace App\Models\Tutorials;

use App\Models\Localization\Locale;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P05.02 one language version of a tutorial step. Written only through TutorialStepService,
 * which keeps sort_order, applies_to_role and is_active identical across a step's languages.
 *
 * @property int $id
 * @property string $step_code
 * @property string $locale_code
 * @property string $title
 * @property string $description
 * @property int $sort_order
 * @property string|null $applies_to_role
 * @property bool $is_active
 */
class TutorialStep extends Model
{
    public const SHARED = ['sort_order', 'applies_to_role', 'is_active'];

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code', 'code');
    }
}
