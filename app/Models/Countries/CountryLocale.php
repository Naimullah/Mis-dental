<?php

namespace App\Models\Countries;

use App\Models\Localization\Locale;
use Database\Factories\Countries\CountryLocaleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A language used in a country. Keyed by country and language (no single id); at most one link per country is the
 * default. Links are added, defaulted and removed by CountryLocaleService with the query builder, which keeps the
 * country row locked and writes the audit record. The database refuses a link that changes its country or language.
 *
 * @property string $country_code
 * @property string $locale_code
 * @property bool $is_default
 */
class CountryLocale extends Pivot
{
    /** @use HasFactory<CountryLocaleFactory> */
    use HasFactory;

    protected $table = 'country_locales';

    public $timestamps = false;

    public $incrementing = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    /** @return BelongsTo<Country, $this> */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'iso2');
    }

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code', 'code');
    }
}
