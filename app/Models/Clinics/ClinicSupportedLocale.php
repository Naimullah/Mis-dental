<?php

namespace App\Models\Clinics;

use Illuminate\Database\Eloquent\Relations\Pivot;

class ClinicSupportedLocale extends Pivot
{
    protected $table = 'clinic_supported_locales';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'is_default' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }
}
