<?php

namespace App\Models\Branches;

use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Models\Clinics\Clinic;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

/**
 * T02.02 — Branch Addresses
 *
 * Physical operating addresses belonging to clinic branches.
 *
 * The country is inherited from clinic_branches.country_iso2.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property int|null $administrative_area_id
 * @property string $address_type
 * @property string $city_or_locality
 * @property string|null $district_or_neighborhood
 * @property string|null $street_address
 * @property string|null $building_name
 * @property string|null $postal_code
 * @property string|null $landmark
 * @property string|null $directions
 * @property string|null $latitude
 * @property string|null $longitude
 * @property bool $is_primary
 */
class BranchAddress extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'branch_addresses';

    protected $primaryKey = 'id';

    public $incrementing = true;

    protected $keyType = 'int';

    public $timestamps = true;

    /**
     * Clinic and branch identities are assigned
     * explicitly by the service, never from
     * mass-assigned request input.
     */
    protected $fillable = [
        'administrative_area_id',
        'address_type',
        'city_or_locality',
        'district_or_neighborhood',
        'street_address',
        'building_name',
        'postal_code',
        'landmark',
        'directions',
        'latitude',
        'longitude',
        'is_primary',
    ];

    protected $attributes = [
        'is_primary' => false,
    ];

    /**
     * Cast database attributes.
     *
     * Decimal coordinates are represented as strings
     * to preserve their configured precision.
     */
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'clinic_id' => 'integer',
            'branch_id' => 'integer',
            'administrative_area_id' => 'integer',
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
            'is_primary' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * Protect address identity during Eloquent updates.
     */
    protected static function booted(): void
    {
        static::updating(function (BranchAddress $address): void {
            foreach (
                [
                    'id',
                    'clinic_id',
                    'branch_id',
                    'created_at',
                ] as $field
            ) {
                if ($address->isDirty($field)) {
                    throw new LogicException(
                        "Branch address {$field} cannot be changed."
                    );
                }
            }
        });
    }

    /**
     * Owning clinic.
     *
     * @return BelongsTo<Clinic, $this>
     */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(
            Clinic::class,
            'clinic_id'
        );
    }

    /**
     * Owning clinic branch.
     *
     * The database enforces the matching
     * clinic_id and branch_id pair.
     *
     * @return BelongsTo<ClinicBranch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(
            ClinicBranch::class,
            'branch_id'
        );
    }

    /**
     * Administrative area of the address.
     *
     * @return BelongsTo<AdministrativeArea, $this>
     */
    public function administrativeArea(): BelongsTo
    {
        return $this->belongsTo(
            AdministrativeArea::class,
            'administrative_area_id'
        );
    }
}
