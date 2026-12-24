<?php

namespace App\Models\Inventory;

use App\Enums\SupplierStatus;
use Database\Factories\Inventory\SupplierFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class Supplier extends Model
{
    /** @use HasFactory<SupplierFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $fillable = ['legal_name', 'contact_name', 'phone_e164', 'email', 'country_code'];

    protected $hidden = ['phone_e164', 'email'];

    protected $attributes = ['status' => 'active'];

    protected static function newFactory(): SupplierFactory
    {
        return SupplierFactory::new();
    }

    protected function casts(): array
    {
        return ['status' => SupplierStatus::class];
    }

    // Keep the clinic predicate on Eloquent updates, including soft deletion and restore.
    protected function setKeysForSaveQuery($query)
    {
        return parent::setKeysForSaveQuery($query)->where('clinic_id', $this->getRawOriginal('clinic_id'));
    }
}
