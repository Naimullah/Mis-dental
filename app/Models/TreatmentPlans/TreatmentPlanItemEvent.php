<?php

namespace App\Models\TreatmentPlans;

use App\Enums\TreatmentPlanItemStatus;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One step in the state history of a treatment plan item (the first record has no from status). Append-only: the
 * database refuses changes and deletes. Written only by the treatment plan item service. It holds no clinical text.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $item_id
 * @property TreatmentPlanItemStatus|null $from_status
 * @property TreatmentPlanItemStatus $to_status
 * @property int $actor_id
 * @property Carbon $occurred_at
 */
class TreatmentPlanItemEvent extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'from_status' => TreatmentPlanItemStatus::class, 'to_status' => TreatmentPlanItemStatus::class];
    }

    /** @return BelongsTo<TreatmentPlanItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(TreatmentPlanItem::class, 'item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
