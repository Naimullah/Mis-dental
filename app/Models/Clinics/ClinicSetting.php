<?php

namespace App\Models\Clinics;

use App\Models\Teeth\ToothNumberingSystem;
use Database\Factories\Clinics\ClinicSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $clinic_id
 * @property bool|null $online_booking_enabled
 * @property bool|null $patient_portal_enabled
 * @property bool|null $cross_branch_patient_access_enabled
 * @property bool|null $require_patient_grant
 * @property int|null $appointment_buffer_minutes
 * @property string|null $default_dental_numbering_code
 * @property string|null $default_paper_size
 */
#[Fillable([
    'online_booking_enabled', 'patient_portal_enabled', 'appointment_buffer_minutes',
    'cross_branch_patient_access_enabled',
    'default_dental_numbering_code', 'default_paper_size',
])]
class ClinicSetting extends Model
{
    /** @use HasFactory<ClinicSettingFactory> */
    use HasFactory;

    public const PAPER_SIZES = ['A4', 'Letter'];

    protected $attributes = [
        'online_booking_enabled' => false,
        'patient_portal_enabled' => false,
        'cross_branch_patient_access_enabled' => false,
        'require_patient_grant' => true,
        'appointment_buffer_minutes' => 0,
        'default_dental_numbering_code' => 'fdi',
        'default_paper_size' => 'A4',
    ];

    protected function casts(): array
    {
        return [
            'online_booking_enabled' => 'boolean',
            'patient_portal_enabled' => 'boolean',
            'cross_branch_patient_access_enabled' => 'boolean',
            'require_patient_grant' => 'boolean',
            'appointment_buffer_minutes' => 'integer',
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ToothNumberingSystem, $this> */
    public function dentalNumberingSystem(): BelongsTo
    {
        return $this->belongsTo(ToothNumberingSystem::class, 'default_dental_numbering_code');
    }
}
