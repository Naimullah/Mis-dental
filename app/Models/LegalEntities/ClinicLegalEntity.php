<?php

namespace App\Models\LegalEntities;

use App\Enums\ClinicLegalEntityStatus;
use App\Models\Clinics\Clinic;
use Carbon\CarbonImmutable;
use Database\Factories\LegalEntities\ClinicLegalEntityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $clinic_id
 * @property string $country_code
 * @property string $legal_name
 * @property string|null $registration_number
 * @property string|null $tax_identifier_encrypted
 * @property ClinicLegalEntityStatus $registration_status
 * @property CarbonImmutable|null $registered_at
 */
#[Fillable(['country_code', 'legal_name', 'registration_number', 'registered_at'])]
#[Hidden(['tax_identifier_encrypted'])]
class ClinicLegalEntity extends Model
{
    /** @use HasFactory<ClinicLegalEntityFactory> */
    use HasFactory;

    protected $attributes = ['registration_status' => 'draft'];

    protected function casts(): array
    {
        return [
            'registration_status' => ClinicLegalEntityStatus::class,
            'registered_at' => 'immutable_date:Y-m-d',
            'tax_identifier_encrypted' => 'encrypted',
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return HasMany<LegalEntityTaxRegistration, $this> */
    public function taxRegistrations(): HasMany
    {
        return $this->hasMany(LegalEntityTaxRegistration::class, 'legal_entity_id');
    }
}
