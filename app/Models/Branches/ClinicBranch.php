<?php

namespace App\Models\Branches;

use App\Enums\BranchStatus;
use App\Models\Clinics\Clinic;
use App\Models\LegalEntities\ClinicLegalEntity;
use App\Models\Localization\Locale;
use App\Models\Users\UserBranchMembership;
use Database\Factories\Branches\ClinicBranchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A branch of a clinic. The code and clinic never change; status and the main-branch flag
 * only change through BranchService; branches are never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int|null $legal_entity_id
 * @property string $code
 * @property string $name
 * @property string|null $country_iso2
 * @property string|null $time_zone
 * @property string|null $currency_code
 * @property string|null $default_locale_code
 * @property BranchStatus $status
 * @property bool $is_main_branch
 * @property Carbon|null $opened_on
 */
#[Fillable(['name', 'country_iso2', 'time_zone', 'currency_code', 'default_locale_code', 'opened_on', 'legal_entity_id'])]
class ClinicBranch extends Model
{
    /** @use HasFactory<ClinicBranchFactory> */
    use HasFactory;

    protected $table = 'clinic_branches';

    protected $attributes = ['status' => 'draft', 'is_main_branch' => false];

    protected function casts(): array
    {
        return ['status' => BranchStatus::class, 'is_main_branch' => 'boolean', 'opened_on' => 'date:Y-m-d', 'legal_entity_id' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (ClinicBranch $branch): void {
            if ($branch->isDirty('code') || $branch->isDirty('clinic_id')) {
                throw new LogicException("A branch's code and clinic cannot be changed after creation.");
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Branches are never deleted; close them instead.');
        });
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsToMany<Locale, $this, BranchSupportedLocale, 'pivot'> */
    public function supportedLocales(): BelongsToMany
    {
        return $this->belongsToMany(Locale::class, 'branch_supported_locales', 'branch_id', 'locale_code')
            ->using(BranchSupportedLocale::class)->withPivot('clinic_id', 'is_enabled', 'is_default');
    }

    /** @return HasOne<BranchSetting, $this> */
    public function settings(): HasOne
    {
        return $this->hasOne(BranchSetting::class, 'branch_id');
    }

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'default_locale_code', 'code');
    }

    /** @return BelongsTo<ClinicLegalEntity, $this> */
    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(ClinicLegalEntity::class);
    }

    /** @return HasMany<BranchContact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(BranchContact::class, 'branch_id');
    }

    /** @return HasMany<BranchLicense, $this> */
    public function licenses(): HasMany
    {
        return $this->hasMany(BranchLicense::class, 'branch_id');
    }

    /** @return HasMany<BranchWorkingHour, $this> */
    public function workingHours(): HasMany
    {
        return $this->hasMany(BranchWorkingHour::class, 'branch_id');
    }

    /** @return HasMany<BranchTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(BranchTranslation::class, 'branch_id');
    }

    /** @return HasMany<BranchClosure, $this> */
    public function closures(): HasMany
    {
        return $this->hasMany(BranchClosure::class, 'branch_id');
    }

    /**
     * Physical addresses belonging to this branch.
     *
     * @return HasMany<BranchAddress, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(
            BranchAddress::class,
            'branch_id'
        );
    }

    /** @return HasMany<UserBranchMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(UserBranchMembership::class, 'branch_id');
    }
}
