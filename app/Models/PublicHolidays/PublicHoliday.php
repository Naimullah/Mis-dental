<?php

namespace App\Models\PublicHolidays;

use App\Enums\PublicHolidayStatus;
use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Models\Countries\Country;
use Carbon\CarbonImmutable;
use Database\Factories\PublicHolidays\PublicHolidayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table 093 public holiday of a country, nationwide or for one administrative area. Only confirmed holidays are in force.
 *
 * @property CarbonImmutable $holiday_date
 * @property PublicHolidayStatus $status
 */
class PublicHoliday extends Model
{
    /** @use HasFactory<PublicHolidayFactory> */
    use HasFactory;

    /** @var list<string> */
    public const STATUSES = ['draft', 'confirmed', 'cancelled'];

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d';

    protected $fillable = ['country_code', 'administrative_area_id', 'holiday_date', 'name', 'status'];

    protected function casts(): array
    {
        return ['administrative_area_id' => 'integer', 'holiday_date' => 'immutable_date:Y-m-d', 'status' => PublicHolidayStatus::class];
    }

    /** @return BelongsTo<Country, $this> */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'iso2');
    }

    /** @return BelongsTo<AdministrativeArea, $this> */
    public function administrativeArea(): BelongsTo
    {
        return $this->belongsTo(AdministrativeArea::class);
    }
}
