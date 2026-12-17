<?php

namespace App\Models\ClinicRooms;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use Database\Factories\ClinicRooms\ClinicRoomFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A room of one branch. Clinic, branch and code are set once; name, type and the active flag are editable.
 * Rooms are archived, never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $branch_id
 * @property string $code
 * @property string $name
 * @property string $room_type
 * @property bool $is_active
 */
#[Fillable(['name', 'room_type', 'is_active'])]
class ClinicRoom extends Model
{
    /** @use HasFactory<ClinicRoomFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = ['is_active' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<ClinicBranch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(ClinicBranch::class, 'branch_id');
    }

    /**
     * @param  Builder<ClinicRoom>  $query
     * @return Builder<ClinicRoom>
     */
    public function scopeForBranch(Builder $query, int $clinicId, int $branchId): Builder
    {
        return $query->where('clinic_rooms.clinic_id', $clinicId)->where('clinic_rooms.branch_id', $branchId);
    }
}
