<?php

namespace App\Models\Tutorials;

use Database\Factories\Tutorials\TutorialStepTranslationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $locale_code
 * @property string $title
 * @property string|null $description
 */
final class TutorialStepTranslation extends Model
{
    /** @use HasFactory<TutorialStepTranslationFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['locale_code', 'title', 'description'];

    /** @return BelongsTo<TutorialStep, $this> */
    public function step(): BelongsTo
    {
        return $this->belongsTo(TutorialStep::class, 'tutorial_step_id');
    }
}
