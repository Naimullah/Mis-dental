<?php

namespace App\Models\Patients;

use Database\Factories\Patients\PatientDuplicateReviewFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['notes'])]
final class PatientDuplicateReview extends Model
{
    /** @use HasFactory<PatientDuplicateReviewFactory> */
    use HasFactory;

    public const RESULTS = ['duplicate', 'distinct', 'inconclusive'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['reviewed_at' => 'immutable_datetime'];
    }
}
