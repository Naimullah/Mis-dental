<?php

namespace App\Models\Services;

use Database\Factories\Services\ServiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table 43: a platform service. Written only through Services; never deleted. */
class Service extends Model
{
    /** @use HasFactory<ServiceFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $attributes = ['is_active' => true];

    protected $fillable = ['category_id', 'name', 'default_duration_minutes'];

    /** @return BelongsTo<ServiceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'category_id');
    }

    /** @return HasMany<ServiceTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(ServiceTranslation::class, 'service_id');
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'category_id' => 'integer', 'default_duration_minutes' => 'integer'];
    }
}
