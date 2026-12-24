<?php

namespace App\Models\DiagnosisCodes;

use Database\Factories\DiagnosisCodes\DiagnosisCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A dental diagnosis code (for example DENTAL_CARIES) that later diagnoses reference by code. Global, managed by the
 * platform. The code never changes; archived only when inactive and unprotected; a label may be active only when it
 * is listed as clinically reviewed in config/diagnosis-codes.php.
 *
 * @property int $id
 * @property string $code
 * @property string $english_name
 * @property bool $is_active
 */
#[Fillable(['code', 'english_name', 'is_active'])]
class DiagnosisCode extends Model
{
    /** @use HasFactory<DiagnosisCodeFactory> */
    use HasFactory, SoftDeletes;

    public const PROTECTED_CODES = ['DENTAL_CARIES', 'PULPITIS', 'GINGIVITIS'];

    protected $attributes = ['is_active' => false];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
