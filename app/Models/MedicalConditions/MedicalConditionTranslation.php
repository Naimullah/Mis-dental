<?php

namespace App\Models\MedicalConditions;

use Database\Factories\MedicalConditions\MedicalConditionTranslationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One label per condition and language (composite key). Writes belong to a service that
 * uses the explicit key columns; Eloquent's single-key update/delete helpers do not apply.
 */
class MedicalConditionTranslation extends Model
{
    /** @use HasFactory<MedicalConditionTranslationFactory> */
    use HasFactory, SoftDeletes;

    protected $table = 'medical_condition_translations';

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = null;

    protected $fillable = ['condition_id', 'locale_code', 'display_name', 'description'];

    /** @return BelongsTo<MedicalCondition, $this> */
    public function condition(): BelongsTo
    {
        return $this->belongsTo(MedicalCondition::class, 'condition_id')->withTrashed();
    }
}
