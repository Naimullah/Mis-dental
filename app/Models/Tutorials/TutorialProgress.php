<?php

namespace App\Models\Tutorials;

use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use Database\Factories\Tutorials\TutorialProgressFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * P05.03 a user's completion of one tutorial step, in one tenant (clinic_id empty for
 * platform users).
 *
 * @property \Carbon\CarbonImmutable|null $completed_at
 * @property int $id
 * @property int|null $clinic_id
 * @property int $user_id
 * @property string $step_code
 */
class TutorialProgress extends Model
{
    /** @use HasFactory<TutorialProgressFactory> */
    use HasFactory, SoftDeletes;

    protected $table = 'tutorial_progress';

    public $timestamps = false;

    protected $fillable = ['clinic_id', 'user_id', 'step_code', 'completed_at'];

    protected function casts(): array
    {
        return ['completed_at' => 'immutable_datetime', 'clinic_id' => 'integer', 'user_id' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }
}
