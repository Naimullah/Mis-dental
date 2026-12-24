<?php

namespace App\Models\FindingCodes;

use Database\Factories\FindingCodes\FindingCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A dental finding code (for example CARIES) that later dental findings reference by code. Global, managed by the
 * platform. The code never changes; archived only when inactive and unprotected; a label may be active only when it
 * is listed as clinically reviewed in config/finding-codes.php.
 *
 * @property int $id
 * @property string $code
 * @property string $english_name
 * @property bool $is_active
 */
#[Fillable(['code', 'english_name', 'is_active'])]
class FindingCode extends Model
{
    /** @use HasFactory<FindingCodeFactory> */
    use HasFactory, SoftDeletes;

    public const PROTECTED_CODES = ['CARIES', 'MISSING_TOOTH', 'RESTORATION'];

    protected $attributes = ['is_active' => false];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
