<?php

namespace App\Models\Clinics;

use App\Enums\ClinicContactType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClinicContact extends Model
{
    use SoftDeletes;

    public const UPDATED_AT = null;

    protected $attributes = ['is_primary' => false, 'is_public' => false];

    protected function casts(): array
    {
        return [
            'contact_type' => ClinicContactType::class,
            'is_primary' => 'boolean',
            'is_public' => 'boolean',
        ];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }
}
