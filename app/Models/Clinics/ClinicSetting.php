<?php

namespace App\Models\Clinics;

use App\Models\Teeth\ToothNumberingSystem;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'online_booking_enabled', 'patient_portal_enabled', 'appointment_buffer_minutes',
    'cross_branch_patient_access_enabled',
    'default_dental_numbering_code', 'default_paper_size',
])]
/**
 * @property int|null $appointment_buffer_minutes
 * @property bool|null $online_booking_enabled
 */
class ClinicSetting extends Model
{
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
