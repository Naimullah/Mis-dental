<?php

namespace App\Models\ClinicServices;

use App\Models\Scopes\HidesRemoved;
use Database\Factories\ClinicServices\ClinicServiceTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Table 46: read-only view of a clinic service's translations. Written only through ClinicServiceTranslations. */
#[ScopedBy([HidesRemoved::class])]
class ClinicServiceTranslation extends Model
{
    /** @use HasFactory<ClinicServiceTranslationFactory> */
    use HasFactory;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $guarded = ['*'];
}
