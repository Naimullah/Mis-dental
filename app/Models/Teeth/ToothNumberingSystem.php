<?php

namespace App\Models\Teeth;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ToothNumberingSystem extends Model
{
    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    public function translations(): HasMany
    {
        return $this->hasMany(ToothNumberingSystemTranslation::class, 'numbering_system_code');
    }

    public function scopeWithLocalizedName(Builder $query, string $locale): Builder
    {
        return $query->addSelect([
            'localized_name' => \App\Support\CatalogLocale::preferred(ToothNumberingSystemTranslation::query()
                ->select('display_name')
                ->whereColumn('numbering_system_code', 'tooth_numbering_systems.code'), $locale),
        ]);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
