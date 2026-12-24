<?php

namespace App\Models\Dentists;

use Database\Factories\Dentists\DentistSpecialtyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 110 association with a composite key (dentist_id, specialty_id). Read and factory use only: every write
 * goes through DentistSpecialties, which addresses rows by both keys.
 *
 * @property int $dentist_id
 * @property int $specialty_id
 * @property int $clinic_id
 * @property string|null $deleted_at
 */
class DentistSpecialty extends Model
{
    /** @use HasFactory<DentistSpecialtyFactory> */
    use HasFactory;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'dentist_id';

    protected static function newFactory(): DentistSpecialtyFactory
    {
        return DentistSpecialtyFactory::new();
    }
}
