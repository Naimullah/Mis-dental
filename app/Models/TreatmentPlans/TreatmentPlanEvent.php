<?php

namespace App\Models\TreatmentPlans;

use App\Enums\TreatmentPlanStatus;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One step in the state history of a treatment plan (the first record has no from status). Append-only: the database
 * refuses changes and deletes. Written only by the treatment plan service. It holds no clinical text.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $plan_id
 * @property TreatmentPlanStatus|null $from_status
 * @property TreatmentPlanStatus $to_status
 * @property int $actor_id
 * @property Carbon $occurred_at
 */
class TreatmentPlanEvent extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'from_status' => TreatmentPlanStatus::class, 'to_status' => TreatmentPlanStatus::class];
    }

    /** @return BelongsTo<TreatmentPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(TreatmentPlan::class, 'plan_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
