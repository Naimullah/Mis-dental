<?php

namespace App\Models\Currencies;

use App\Models\Scopes\HidesRemoved;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Relations\Pivot;

#[ScopedBy([HidesRemoved::class])]
class CurrencyTranslation extends Pivot
{
    protected $table = 'currency_translations';

    public $timestamps = false;
}
