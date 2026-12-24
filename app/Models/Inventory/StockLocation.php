<?php

namespace App\Models\Inventory;

use App\Enums\StockLocationStatus;
use Database\Factories\Inventory\StockLocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/** @property int $id @property int $clinic_id @property int $branch_id @property string $code @property string $name @property string $location_type @property StockLocationStatus $status @property Carbon|null $deleted_at */
final class StockLocation extends Model
{
    /** @use HasFactory<StockLocationFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['code', 'name', 'location_type'];

    protected $attributes = ['status' => 'active'];

    protected static function newFactory(): StockLocationFactory
    {
        return StockLocationFactory::new();
    }

    protected function casts(): array
    {
        return ['status' => StockLocationStatus::class];
    }
}
