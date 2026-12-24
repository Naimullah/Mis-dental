<?php

namespace App\Models\Specialties;

use Database\Factories\Specialties\SpecialtyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 109 dental specialty. Written only through SpecialtyService; deactivated, never deleted.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property bool $is_active
 */
class Specialty extends Model
{
    /** @use HasFactory<SpecialtyFactory> */
    use HasFactory;

    public const CODE_PATTERN = '/\A[A-Z][A-Z0-9_]{1,39}\z/';

    public $timestamps = false;

    protected $fillable = ['code', 'name', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected static function newFactory(): SpecialtyFactory
    {
        return SpecialtyFactory::new();
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
