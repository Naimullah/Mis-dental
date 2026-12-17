<?php

namespace App\Models\LegalEntities;

use App\Enums\ClinicLegalEntityStatus;
use App\Models\Clinics\Clinic;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['country_code', 'legal_name', 'registration_number', 'registered_at'])]
#[Hidden(['tax_identifier_encrypted'])]
class ClinicLegalEntity extends Model
{
    protected $attributes = ['registration_status' => 'draft'];

    protected function casts(): array
    {
        return [
            'registration_status' => ClinicLegalEntityStatus::class,
            'registered_at' => 'immutable_date:Y-m-d',
            'tax_identifier_encrypted' => 'encrypted',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function taxRegistrations(): HasMany
    {
        return $this->hasMany(LegalEntityTaxRegistration::class, 'legal_entity_id');
    }
}
