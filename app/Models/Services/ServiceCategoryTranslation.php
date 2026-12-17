<?php

namespace App\Models\Services;

use App\Models\Scopes\HidesRemoved;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;

/** Table 42: read-only view of a category's translations. Written only through ServiceCategoryTranslations. */
#[ScopedBy([HidesRemoved::class])]
class ServiceCategoryTranslation extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $guarded = ['*'];
}
