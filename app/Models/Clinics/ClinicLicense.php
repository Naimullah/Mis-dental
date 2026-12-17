<?php

namespace App\Models\Clinics;

use App\Enums\ClinicLicenseStatus;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\LicenseTypes\LicenseType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** License held by a clinic's legal entity. The document key is not editable here. */
#[Fillable(['license_number', 'issued_on', 'expires_on'])]
class ClinicLicense extends Model
{
    public $timestamps = false;

    protected $attributes = ['verification_status' => 'pending'];

    protected function casts(): array
    {
        return [
            'verification_status' => ClinicLicenseStatus::class,
            'issued_on' => 'date:Y-m-d',
            'expires_on' => 'date:Y-m-d',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $license): void {
            $license->created_at ??= now();
        });
        static::updating(function (self $license): void {
            if ($license->isDirty(['clinic_id', 'legal_entity_id', 'license_type_id', 'created_at', 'document_storage_key'])) {
                throw new LogicException('This clinic license field cannot be changed.');
            }
        });
        static::deleting(function (): void {
            throw new LogicException('Clinic licenses cannot be deleted.');
        });
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(ClinicLegalEntity::class);
    }

    public function licenseType(): BelongsTo
    {
        return $this->belongsTo(LicenseType::class);
    }
}
