<?php

namespace App\Models\LegalEntities;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['tax_number_encrypted'])]
class LegalEntityTaxRegistration extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['tax_number_encrypted' => 'encrypted'];
    }

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(ClinicLegalEntity::class);
    }
}
