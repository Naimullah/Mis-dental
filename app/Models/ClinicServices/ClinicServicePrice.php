<?php

namespace App\Models\ClinicServices;

use Database\Factories\ClinicServices\ClinicServicePriceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Table 47: one price of a clinic service. Dates stay 'Y-m-d' text; written only through ClinicServicePrices. */
class ClinicServicePrice extends Model
{
    /** @use HasFactory<ClinicServicePriceFactory> */
    use HasFactory;

    use SoftDeletes;

    public $timestamps = false;

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'clinic_id' => 'integer', 'clinic_service_id' => 'integer'];
    }

    /** @return BelongsTo<ClinicService, $this> */
    public function clinicService(): BelongsTo
    {
        return $this->belongsTo(ClinicService::class);
    }
}
