<?php

namespace App\Services;

use App\Enums\SubscriptionPlanStatus;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** P04.07 list, save and remove plan translations, and resolve the name to show. */
class SubscriptionPlanTranslations
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** The translated name for the language, otherwise the plan's own name. */
    public function displayName(SubscriptionPlan $plan, string $locale): string
    {
        return DB::table('subscription_plan_translations')->where(['plan_id' => $plan->id, 'locale_code' => $locale])
            ->whereNull('deleted_at')->value('display_name') ?? $plan->name;
    }

    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'locale' => ['nullable', 'string', 'max:20'],
            'sort' => ['sometimes', Rule::in(['locale_code', 'display_name'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'locale' => null, 'sort' => 'locale_code', 'direction' => 'asc'];
    }

    public function paginate(SubscriptionPlan $plan, array $filters): LengthAwarePaginator
    {
        $query = DB::table('subscription_plan_translations')->where('plan_id', $plan->id)->whereNull('deleted_at')
            ->select('locale_code', 'display_name', 'public_description');
        if (filled($filters['q'])) {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(LOWER(display_name) LIKE ? ESCAPE '!' OR LOWER(COALESCE(public_description, '')) LIKE ? ESCAPE '!')", [$term, $term]);
        }
        if ($filters['locale'] !== null) {
            $query->where('locale_code', $filters['locale']);
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('locale_code')->paginate(20)->withQueryString();
    }

    /** @param array{display_name: string, public_description?: ?string} $data */
    public function save(User $actor, SubscriptionPlan $plan, Locale $locale, array $data): void
    {
        $this->write($actor, $plan, function (SubscriptionPlan $plan) use ($actor, $locale, $data): void {
            if (! Locale::query()->lockForUpdate()->findOrFail($locale->code)->is_active) {
                throw ValidationException::withMessages(['locale_code' => __('Only enabled languages can have translations.')]);
            }

            $key = ['plan_id' => $plan->id, 'locale_code' => $locale->code];
            $values = ['display_name' => $data['display_name'], 'public_description' => $data['public_description'] ?? null];
            $previous = DB::table('subscription_plan_translations')->where($key)->whereNull('deleted_at')->first(array_keys($values));
            if ($previous !== null && (array) $previous === $values) {
                return;
            }

            DB::table('subscription_plan_translations')->updateOrInsert($key, [...$values, 'deleted_at' => null]);
            $this->record($previous === null ? 'created' : 'updated', $actor, $plan, $locale);
        });
    }

    public function remove(User $actor, SubscriptionPlan $plan, Locale $locale): void
    {
        $this->write($actor, $plan, function (SubscriptionPlan $plan) use ($actor, $locale): void {
            if (DB::table('subscription_plan_translations')->where(['plan_id' => $plan->id, 'locale_code' => $locale->code])->whereNull('deleted_at')->update(['deleted_at' => now()]) > 0) {
                $this->record('removed', $actor, $plan, $locale);
            }
        });
    }

    private function write(User $actor, SubscriptionPlan $plan, callable $operation): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_SUBSCRIPTION_PLAN_TRANSLATIONS);

        DB::transaction(function () use ($plan, $operation): void {
            $plan = SubscriptionPlan::query()->lockForUpdate()->findOrFail($plan->id);
            if ($plan->status === SubscriptionPlanStatus::Retired) {
                throw ValidationException::withMessages(['display_name' => __('A retired plan cannot be changed.')]);
            }
            $operation($plan);
        });
    }

    private function record(string $action, User $actor, SubscriptionPlan $plan, Locale $locale): void
    {
        $this->audit->record('subscription_plan.translation_'.$action, 'subscription_plan_translation', $plan->id.':'.$locale->code, $actor);
    }
}
