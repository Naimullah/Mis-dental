<?php

namespace App\Models\Employees;

use App\Enums\EmployeeDocumentType;
use App\Models\Users\User;
use Carbon\CarbonImmutable;
use Database\Factories\Employees\EmployeeDocumentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Table 106 private HR file. Written only through EmployeeDocuments; archived, never deleted.
 * storage_key never leaves the server.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $employee_id
 * @property EmployeeDocumentType $document_type
 * @property string $storage_key
 * @property string $mime_type
 * @property int $uploaded_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $deleted_at
 */
class EmployeeDocument extends Model
{
    /** @use HasFactory<EmployeeDocumentFactory> */
    use HasFactory, SoftDeletes;

    public const UPDATED_AT = null;

    protected $fillable = ['document_type'];

    protected $hidden = ['storage_key'];

    protected static function newFactory(): EmployeeDocumentFactory
    {
        return EmployeeDocumentFactory::new();
    }

    protected function casts(): array
    {
        return ['document_type' => EmployeeDocumentType::class, 'created_at' => 'immutable_datetime', 'deleted_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
