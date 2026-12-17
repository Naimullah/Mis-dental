<?php

namespace App\Models\ClinicRooms;

use App\Models\Scopes\HidesRemoved;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[ScopedBy([HidesRemoved::class])]
final class ClinicRoomTranslation extends Model
{
    use HasFactory;

    public $incrementing = false;

    protected $primaryKey = null;

    protected function setKeysForSelectQuery($query)
    {
        foreach (['clinic_id', 'room_id', 'locale_code'] as $key) {
            $query->where($key, $this->getRawOriginal($key));
        }

        return $query;
    }

    protected function setKeysForSaveQuery($query)
    {
        return $this->setKeysForSelectQuery($query);
    }
}
