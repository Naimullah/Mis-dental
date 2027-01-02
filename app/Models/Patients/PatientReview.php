<?php

namespace App\Models\Patients;

use App\Enums\PatientReviewStatus;
use Database\Factories\Patients\PatientReviewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int $consent_id
 * @property int $rating
 * @property string $review_text
 * @property PatientReviewStatus $moderation_status
 * @property string|null $authored_locale_code
 */
final class PatientReview extends Model
{
    /** @use HasFactory<PatientReviewFactory> */
    use HasFactory;
    use SoftDeletes;

    public $timestamps = false;

    protected $hidden = ['review_text', 'patient_id', 'consent_id'];

    protected $casts = [
        'review_text' => 'encrypted',
        'moderation_status' => PatientReviewStatus::class,
        'rating' => 'integer',
    ];
}
