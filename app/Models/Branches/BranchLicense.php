<?php

namespace App\Models\Branches;

use App\Enums\ClinicLicenseStatus;
use App\Models\LicenseTypes\LicenseType;
use Database\Factories\Branches\BranchLicenseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['license_number', 'issuing_authority', 'issued_on', 'expires_on', 'document_storage_key'])]
#[Hidden(['document_storage_key'])]
class BranchLicense extends Model
{
    /** @use HasFactory<BranchLicenseFactory> */
    use HasFactory;

    use SoftDeletes;

    public const UPDATED_AT = null;

    protected $attributes = ['verification_status' => 'pending'];

    protected function casts(): array
    {
        return ['verification_status' => ClinicLicenseStatus::class];
    }

    protected static function newFactory(): BranchLicenseFactory
    {
        return BranchLicenseFactory::new();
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
