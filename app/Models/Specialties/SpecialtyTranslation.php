<?php

namespace App\Models\Specialties;

use Database\Factories\Specialties\SpecialtyTranslationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Translation rows are addressed by their full composite key in SpecialtyTranslations. */
class SpecialtyTranslation extends Model
{
    /** @use HasFactory<SpecialtyTranslationFactory> */
    use HasFactory;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'specialty_id';

    protected $fillable = ['specialty_id', 'locale_code', 'display_name', 'description'];

    protected static function newFactory(): SpecialtyTranslationFactory
    {
        return SpecialtyTranslationFactory::new();
    }
}
