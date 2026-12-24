<?php

namespace App\Models\Finance;

use Database\Factories\Finance\InventoryCategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $clinic_id
 * @property string $code
 * @property string $name
 * @property bool $is_active
 * @property Carbon|null $deleted_at
 */
final class InventoryCategory extends Model
{
    /** @use HasFactory<InventoryCategoryFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['code', 'name'];

    protected $attributes = ['is_active' => true];

    protected static function newFactory(): InventoryCategoryFactory
    {
        return InventoryCategoryFactory::new();
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
