<?php

namespace App\Models\Tutorials;

use Database\Factories\Tutorials\TutorialStepFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $step_code
 * @property int $sort_order
 * @property string $applies_to_role
 * @property bool $is_active
 */
class TutorialStep extends Model
{
    /** @use HasFactory<TutorialStepFactory> */
    use HasFactory, SoftDeletes;

    public const SHARED = ['sort_order', 'applies_to_role', 'is_active'];
    public const PROTECTED_CODES = ['welcome', 'clinic.profile', 'branch.hours', 'patients.register'];

    public $timestamps = false;

    protected $fillable = ['step_code', ...self::SHARED];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return HasMany<TutorialStepTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(TutorialStepTranslation::class);
    }
}
