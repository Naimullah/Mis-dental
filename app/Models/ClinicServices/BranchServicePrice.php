<?php

namespace App\Models\ClinicServices;

use Database\Factories\ClinicServices\BranchServicePriceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class BranchServicePrice extends Model
{
    /** @use HasFactory<BranchServicePriceFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected function casts(): array { return ['unit_price' => 'decimal:4', 'is_active' => 'boolean']; }

    protected static function newFactory(): BranchServicePriceFactory { return BranchServicePriceFactory::new(); }
}
