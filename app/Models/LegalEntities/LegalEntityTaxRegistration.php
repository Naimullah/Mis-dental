<?php

namespace App\Models\LegalEntities;

use Database\Factories\LegalEntities\LegalEntityTaxRegistrationFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['tax_number_encrypted'])]
class LegalEntityTaxRegistration extends Model
{
    /** @use HasFactory<LegalEntityTaxRegistrationFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['tax_number_encrypted' => 'encrypted'];
    }

    protected function setKeysForSaveQuery($query)
    {
        return parent::setKeysForSaveQuery($query)
            ->where('clinic_id', $this->getRawOriginal('clinic_id'))
            ->where('legal_entity_id', $this->getRawOriginal('legal_entity_id'));
    }

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(ClinicLegalEntity::class);
    }
}
