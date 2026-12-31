<?php

namespace App\Models\TreatmentPlans;

use App\Models\Teeth\Tooth;
use App\Models\Users\User;
use Database\Factories\TreatmentPlans\TreatmentPlanItemToothFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One tooth a treatment plan item covers. Keyed by item and tooth (no single id). Links are only added or removed by the
 * treatment plan item tooth service, with the query builder, while the item is proposed in a draft plan: this model
 * refuses updates and deletes, and the database refuses them afterwards.
 *
 * @property int $plan_item_id
 * @property int $tooth_id
 * @property int $clinic_id
 * @property int $created_by
 * @property Carbon $created_at
 */
class TreatmentPlanItemTooth extends Model
{
    /** @use HasFactory<TreatmentPlanItemToothFactory> */
    use HasFactory;

    protected $table = 'treatment_plan_item_teeth';

    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['*'];

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw new LogicException('Plan item teeth are added and removed by the treatment plan item tooth service only.');
        };
        static::updating($refuse);
        static::deleting($refuse);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<TreatmentPlanItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(TreatmentPlanItem::class, 'plan_item_id');
    }

    /** @return BelongsTo<Tooth, $this> */
    public function tooth(): BelongsTo
    {
        return $this->belongsTo(Tooth::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
