<?php

namespace App\Models\Dentists;

use Database\Factories\Dentists\DentistServiceCompetencyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 111 association with a composite key (dentist_id, clinic_service_id). Read and factory use only: every
 * write goes through DentistServiceCompetencies, which addresses rows by both keys.
 *
 * @property int $clinic_id
 * @property int $dentist_id
 * @property int $clinic_service_id
 * @property bool $is_active
 */
class DentistServiceCompetency extends Model
{
    /** @use HasFactory<DentistServiceCompetencyFactory> */
    use HasFactory;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'dentist_id';

    protected static function newFactory(): DentistServiceCompetencyFactory
    {
        return DentistServiceCompetencyFactory::new();
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
