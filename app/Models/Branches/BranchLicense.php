<?php

namespace App\Models\Branches;

use App\Enums\ClinicLicenseStatus;
use App\Models\LicenseTypes\LicenseType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['license_number', 'issuing_authority', 'issued_on', 'expires_on'])]
#[Hidden(['document_storage_key'])]
class BranchLicense extends Model
{
    public const UPDATED_AT = null;

    protected $attributes = ['verification_status' => 'pending'];

    protected function casts(): array
    {
        return ['verification_status' => ClinicLicenseStatus::class];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class);
    }

    public function licenseType(): BelongsTo
    {
        return $this->belongsTo(LicenseType::class);
    }
}
