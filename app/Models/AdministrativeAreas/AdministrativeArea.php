<?php

namespace App\Models\AdministrativeAreas;

use App\Models\Countries\Country;
use App\Models\Countries\CountryLocale;
use App\Models\Scopes\HidesRemoved;
use Database\Factories\AdministrativeAreas\AdministrativeAreaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use LogicException;

/** P01.05 administrative area. country_code is set once and never changes. */
#[Fillable(['parent_id', 'level_code', 'area_code', 'canonical_name', 'is_active'])]
class AdministrativeArea extends Model
{
    /** @use HasFactory<AdministrativeAreaFactory> */
    use HasFactory, SoftDeletes;

    public const MAX_DEPTH = 6;

    public const PROTECTED_AF_CODES = ['BDS', 'BDG', 'BGL', 'BAL', 'BAM', 'DAY', 'FRA', 'FYB', 'GHA', 'GHO', 'HEL', 'HER', 'JOW', 'KAB', 'KAN', 'KAP', 'KHO', 'KNR', 'KDZ', 'LAG', 'LOG', 'NAN', 'NIM', 'NUR', 'PIA', 'PKA', 'PAN', 'PAR', 'SAM', 'SAR', 'TAK', 'URU', 'WAR', 'ZAB'];

    public function protectedCode(): bool
    {
        return $this->country_code === 'AF' && in_array(strtoupper((string) $this->area_code), self::PROTECTED_AF_CODES, true);
    }

    public $timestamps = false;

    protected function casts(): array
    {
        return ['parent_id' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return Attribute<string, string> */
    protected function countryCode(): Attribute
    {
        return Attribute::make(
            set: function (string $value): string {
                if ($this->exists && $value !== $this->getRawOriginal('country_code')) {
                    throw new LogicException('An administrative area cannot move to another country.');
                }

                return $value;
            },
        );
    }

    /** @return BelongsTo<Country, $this> */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'iso2');
    }

    /** @return BelongsTo<AdministrativeArea, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<AdministrativeArea, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<AdministrativeAreaTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(AdministrativeAreaTranslation::class, 'area_id')
            ->whereHas('locale', fn (Builder $q) => $q->where('is_active', true));
    }

    /** @return HasMany<AdministrativeAreaTranslation, $this> */
    public function removedTranslations(): HasMany
    {
        return $this->translations()->withoutGlobalScope(HidesRemoved::class)->whereNotNull('deleted_at');
    }

    /** @return HasOne<CountryLocale, $this> */
    public function countryDefault(): HasOne
    {
        return $this->hasOne(CountryLocale::class, 'country_code', 'country_code')
            ->where('is_default', true)->whereHas('locale', fn (Builder $q) => $q->where('is_active', true));
    }

    /** @param Builder<AdministrativeArea> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** Requested locale and base, country default, application fallback, canonical name. */
    public function displayName(?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $names = $this->relationLoaded('translations')
            ? $this->translations->pluck('display_name', 'locale_code')
            : $this->translations()->pluck('display_name', 'locale_code');

        $codes = [...self::nameChain($locale), $this->countryDefault?->locale_code, config('app.fallback_locale')];
        foreach ($codes as $code) {
            if (is_string($code) && isset($names[$code]) && $names[$code] !== '') {
                return $names[$code];
            }
        }

        return $this->canonical_name;
    }

    /** @return list<string> exact locale, then its base language (never another language). */
    public static function nameChain(string $locale): array
    {
        return array_values(array_unique([$locale, Str::before($locale, '-')]));
    }
}
