<?php

namespace App\Models\Finance;

use App\Models\Scopes\HidesRemoved;
use Database\Factories\Finance\ExpenseCategoryTranslationFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 120. The key is category and language, so rows are written by query (see ExpenseCategories), not save().
 *
 * @property int $clinic_id
 * @property int $category_id
 * @property string $locale_code
 * @property string $display_name
 * @property string|null $deleted_at
 */
#[ScopedBy([HidesRemoved::class])]
class ExpenseCategoryTranslation extends Model
{
    /** @use HasFactory<ExpenseCategoryTranslationFactory> */
    use HasFactory;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'category_id';

    protected $fillable = ['clinic_id', 'category_id', 'locale_code', 'display_name'];

    protected static function newFactory(): ExpenseCategoryTranslationFactory
    {
        return ExpenseCategoryTranslationFactory::new();
    }
}
