<?php

namespace App\Models\Subscriptions;

use App\Models\Localization\Locale;
use Database\Factories\Subscriptions\SubscriptionPlanTranslationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One row per plan and language. The key has two columns, so saves and deletes match both. */
class SubscriptionPlanTranslation extends Model
{
    /** @use HasFactory<SubscriptionPlanTranslationFactory> */
    use HasFactory, SoftDeletes;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'plan_id';

    protected $fillable = ['display_name', 'public_description'];

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        return $query
            ->where('plan_id', $this->getOriginal('plan_id', $this->getAttribute('plan_id')))
            ->where('locale_code', $this->getOriginal('locale_code', $this->getAttribute('locale_code')));
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery($query)
    {
        return $this->setKeysForSaveQuery($query);
    }

    /** @return BelongsTo<SubscriptionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    /** @return BelongsTo<Locale, $this> */
    public function locale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'locale_code', 'code');
    }
}
