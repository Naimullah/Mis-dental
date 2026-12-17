<?php

namespace App\Models\ClinicServices;

use App\Models\Clinics\Clinic;
use App\Models\Services\Service;
use Database\Factories\ClinicServices\ClinicServiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table 45: a service offered by one clinic. Written only through ClinicServices; never deleted. */
class ClinicService extends Model
{
    /** @use HasFactory<ClinicServiceFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $attributes = ['is_active' => true];

    protected $fillable = ['service_id', 'display_name', 'default_duration_minutes'];

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /** @return HasMany<ClinicServiceTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(ClinicServiceTranslation::class);
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean', 'clinic_id' => 'integer',
            'service_id' => 'integer', 'default_duration_minutes' => 'integer',
        ];
    }
}
