<?php

namespace App\Models\Services;

use Database\Factories\Services\ServiceCategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Table 41: a platform service category. Written only through ServiceCategories; never deleted. */
class ServiceCategory extends Model
{
    /** @use HasFactory<ServiceCategoryFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $attributes = ['is_active' => true];

    protected $fillable = ['name', 'parent_id'];

    /** @return HasMany<ServiceCategoryTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(ServiceCategoryTranslation::class, 'category_id');
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'parent_id' => 'integer'];
    }
}
