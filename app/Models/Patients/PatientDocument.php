<?php

namespace App\Models\Patients;

use App\Enums\PatientDocumentStatus;
use Database\Factories\Patients\PatientDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** @property PatientDocumentStatus $status */
#[Hidden(['storage_key', 'sha256_hex', 'original_name'])]
final class PatientDocument extends Model
{
    /** @use HasFactory<PatientDocumentFactory> */
    use HasFactory;

    public const TYPES = ['radiograph', 'clinical_photo', 'lab_report', 'referral', 'consent', 'other'];
    public const REASONS = ['duplicate', 'wrong_file', 'incorrect_details', 'updated_copy'];
    public const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['status' => PatientDocumentStatus::class];
    }

    protected static function booted(): void
    {
        static::deleting(static fn () => throw new LogicException('Clinical documents are retained.'));
    }
}
