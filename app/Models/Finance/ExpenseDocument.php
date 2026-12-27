<?php

namespace App\Models\Finance;

use App\Enums\ExpenseDocumentType;
use Carbon\CarbonImmutable;
use Database\Factories\Finance\ExpenseDocumentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $expense_id
 * @property ExpenseDocumentType $document_type
 * @property string $storage_key
 * @property int $uploaded_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $deleted_at
 */
final class ExpenseDocument extends Model
{
    /** @use HasFactory<ExpenseDocumentFactory> */
    use HasFactory, SoftDeletes;

    public const UPDATED_AT = null;

    protected $fillable = ['document_type'];

    protected $hidden = ['storage_key'];

    protected static function newFactory(): ExpenseDocumentFactory
    {
        return ExpenseDocumentFactory::new();
    }

    protected function casts(): array
    {
        return ['document_type' => ExpenseDocumentType::class, 'created_at' => 'immutable_datetime', 'deleted_at' => 'immutable_datetime'];
    }
}
