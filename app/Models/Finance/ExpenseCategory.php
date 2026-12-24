<?php

namespace App\Models\Finance;

use Database\Factories\Finance\ExpenseCategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 115. Written only through ExpenseCategories; deactivated, never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property string $code
 * @property string $name
 * @property bool $is_active
 */
class ExpenseCategory extends Model
{
    /** @use HasFactory<ExpenseCategoryFactory> */
    use HasFactory;

    public const CODE_PATTERN = '/\A[A-Z][A-Z0-9_]{1,39}\z/';

    public $timestamps = false;

    protected $fillable = ['code', 'name'];

    protected $attributes = ['is_active' => true];

    protected static function newFactory(): ExpenseCategoryFactory
    {
        return ExpenseCategoryFactory::new();
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
