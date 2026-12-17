<?php

namespace App\Models\Countries;

use App\Models\Scopes\HidesRemoved;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Relations\Pivot;

#[ScopedBy([HidesRemoved::class])]
class CountryTranslation extends Pivot
{
    protected $table = 'country_translations';

    public $timestamps = false;
}
