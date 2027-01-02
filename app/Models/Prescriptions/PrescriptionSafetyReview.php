<?php

namespace App\Models\Prescriptions;

use App\Enums\PrescriptionReviewStatus;
use App\Enums\PrescriptionWarningType;
use Database\Factories\Prescriptions\PrescriptionSafetyReviewFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property PrescriptionWarningType $warning_type
 * @property PrescriptionReviewStatus $review_status
 * @property string $finding_text
 * @property string|null $decision_reason
 * @property int|null $reviewed_by
 * @property string|null $reviewed_at
 */
#[Hidden(['patient_allergy_id', 'finding_text', 'decision_reason', 'context_fingerprint'])]
final class PrescriptionSafetyReview extends Model
{
    /** @use HasFactory<PrescriptionSafetyReviewFactory> */
    use HasFactory;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'warning_type' => PrescriptionWarningType::class,
            'review_status' => PrescriptionReviewStatus::class,
            'finding_text' => 'encrypted',
            'decision_reason' => 'encrypted',
        ];
    }

    /** @return BelongsTo<Prescription, $this> */
    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class)->where('clinic_id', $this->getAttribute('clinic_id'));
    }

    protected static function booted(): void
    {
        static::deleting(static fn () => throw new LogicException('Safety reviews are retained.'));
    }
}
