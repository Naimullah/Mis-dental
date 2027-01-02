<?php

namespace App\Models\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Branches\BranchAddress;
use App\Models\Branches\ClinicBranch;
use App\Models\ClinicServices\ClinicService;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\Localization\Locale;
use App\Models\Roles\Role;
use App\Models\Subscriptions\ClinicSubscription;
use Database\Factories\Clinics\ClinicFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * P05.01 clinic (tenant). The code is the tenant identity and never changes; status only
 * changes through ClinicService; clinics are never deleted.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $short_name
 * @property string $facility_type
 * @property string $ownership_type
 * @property ClinicStatus $status
 * @property string $default_locale_code
 * @property string|null $logo_storage_key
 */
#[Fillable(['name', 'short_name', 'facility_type', 'ownership_type', 'default_locale_code'])]
#[Hidden(['logo_storage_key'])]
class Clinic extends Model
{
    /** @use HasFactory<ClinicFactory> */
    use HasFactory;

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['status' => ClinicStatus::class];
    }

    protected static function booted(): void
    {
        static::updating(function (Clinic $clinic): void {
            if ($clinic->isDirty('code')) {
                throw new LogicException("A clinic's code cannot be changed after creation.");
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Clinics are never deleted; close them instead.');
        });
    }

    /** @return BelongsTo<Locale, $this> */
    public function defaultLocale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'default_locale_code', 'code');
    }

    /** @return HasMany<Role, $this> */
    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(ClinicSubscription::class);
    }

    /** @return HasMany<ClinicUiTranslationOverride, $this> */
    public function uiTranslationOverrides(): HasMany
    {
        return $this->hasMany(ClinicUiTranslationOverride::class);
    }

    public function supportedLocales(): BelongsToMany
    {
        return $this->belongsToMany(Locale::class, 'clinic_supported_locales', 'clinic_id', 'locale_code')
            ->using(ClinicSupportedLocale::class)->withPivot('is_enabled', 'is_default', 'created_at');
    }

    /** @return HasOne<ClinicSetting, $this> */
    public function settings(): HasOne
    {
        return $this->hasOne(ClinicSetting::class);
    }

    /** @return HasMany<ClinicBranch, $this> */
    public function branches(): HasMany
    {
        return $this->hasMany(ClinicBranch::class);
    }

    /** @return HasMany<ClinicLegalEntity, $this> */
    public function legalEntities(): HasMany
    {
        return $this->hasMany(ClinicLegalEntity::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(ClinicAddress::class);
    }

    public function licenses(): HasMany
    {
        return $this->hasMany(ClinicLicense::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(ClinicContact::class);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(ClinicTranslation::class);
    }

    /**
     * Physical addresses across this clinic's branches.
     *
     * @return HasMany<BranchAddress, $this>
     */
    public function branchAddresses(): HasMany
    {
        return $this->hasMany(
            BranchAddress::class,
            'clinic_id'
        );
    }
}
