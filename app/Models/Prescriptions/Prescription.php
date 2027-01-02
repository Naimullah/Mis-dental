<?php

namespace App\Models\Prescriptions;

use App\Enums\PrescriptionStatus;
use Database\Factories\Prescriptions\PrescriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int $patient_id
 * @property int $dentist_id
 * @property int|null $examination_id
 * @property int|null $session_id
 * @property string $prescription_no
 * @property string $prescribed_at
 * @property string|null $authored_locale_code
 * @property string|null $notes
 * @property PrescriptionStatus $status
 * @property int|null $signed_by
 * @property string|null $signed_at
 */
final class Prescription extends Model
{
    /** @use HasFactory<PrescriptionFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $hidden = ['notes'];

    protected function casts(): array
    {
        return ['status' => PrescriptionStatus::class, 'notes' => 'encrypted'];
    }

    protected static function booted(): void
    {
        static::deleting(static fn () => throw new LogicException('Prescriptions are retained.'));
    }
}
