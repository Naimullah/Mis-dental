<?php

namespace App\Models\Services;

use App\Models\Scopes\HidesRemoved;
use Database\Factories\Services\ServiceTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Table 44: read-only view of a service's translations. Written only through ServiceTranslations. */
#[ScopedBy([HidesRemoved::class])]
class ServiceTranslation extends Model
{
    /** @use HasFactory<ServiceTranslationFactory> */
    use HasFactory;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $guarded = ['*'];
}
