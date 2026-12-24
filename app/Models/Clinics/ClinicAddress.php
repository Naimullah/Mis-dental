<?php

namespace App\Models\Clinics;

use App\Enums\ClinicAddressType;
use App\Models\AdministrativeAreas\AdministrativeArea;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Head office or correspondence address of a clinic. Branch sites use branch addresses.
 *
 * @property Carbon|CarbonImmutable $created_at
 */
#[Fillable([
    'country_code', 'administrative_area_id', 'address_type', 'locality_name', 'street_address',
    'building', 'postal_code', 'landmark', 'latitude', 'longitude',
])]
class ClinicAddress extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'address_type' => ClinicAddressType::class,
            'administrative_area_id' => 'integer',
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $address): void {
            $address->created_at ??= now();
        });
        static::updating(function (self $address): void {
            if ($address->isDirty(['clinic_id', 'created_at'])) {
                throw new LogicException('A clinic address cannot move to another clinic.');
            }
        });
        static::deleting(function (): void {
            throw new LogicException('Clinic addresses cannot be deleted.');
        });
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<AdministrativeArea, $this> */
    public function administrativeArea(): BelongsTo
    {
        return $this->belongsTo(AdministrativeArea::class);
    }
}
