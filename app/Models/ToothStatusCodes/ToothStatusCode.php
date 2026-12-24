<?php

namespace App\Models\ToothStatusCodes;

use Database\Factories\ToothStatusCodes\ToothStatusCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A tooth status code (for example PRESENT) that later patient tooth events reference by code. Global, managed by the
 * platform. The code never changes; archived only when inactive and unprotected; a label may be active only when it
 * is listed as clinically reviewed in config/tooth-status-codes.php.
 *
 * @property int $id
 * @property string $code
 * @property string $english_name
 * @property bool $is_active
 */
#[Fillable(['code', 'english_name', 'is_active'])]
class ToothStatusCode extends Model
{
    /** @use HasFactory<ToothStatusCodeFactory> */
    use HasFactory, SoftDeletes;

    public const PROTECTED_CODES = ['PRESENT', 'MISSING', 'IMPACTED'];

    protected $attributes = ['is_active' => false];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
