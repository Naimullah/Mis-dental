<?php

namespace App\Services;

use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\Subscriptions\SubscriptionPlanPrice;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** P04.02 server-side list of one plan's prices: filters, sort and pagination. */
class SubscriptionPlanPriceQuery
{
    public function filters(Request $request): array
    {
        return $request->validate([
            'country' => ['nullable', 'string', 'size:2'],
            'currency' => ['nullable', 'string', 'size:3'],
            'period' => ['nullable', 'integer', Rule::in(SubscriptionPlanPrices::PERIODS)],
            'phase' => ['nullable', Rule::in(['upcoming', 'current', 'ended', 'removed'])],
            'sort' => ['sometimes', Rule::in(['effective_from', 'country_code', 'currency_code', 'billing_period_months', 'amount'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['country' => null, 'currency' => null, 'period' => null, 'phase' => null, 'sort' => 'effective_from', 'direction' => 'desc'];
    }

    public function paginate(SubscriptionPlan $plan, array $filters): LengthAwarePaginator
    {
        $today = SubscriptionPlanPrices::today();
        $decimals = DB::table('currencies')->pluck('minor_units', 'code');
        $query = SubscriptionPlanPrice::query()->where('plan_id', $plan->id);
        if ($filters['phase'] === 'removed') {
            $query = SubscriptionPlanPrice::withTrashed()->where('plan_id', $plan->id)->whereNotNull('deleted_at');
        }

        foreach (['country' => 'country_code', 'currency' => 'currency_code', 'period' => 'billing_period_months'] as $filter => $column) {
            if ($filters[$filter] !== null) {
                $query->where($column, $filters[$filter]);
            }
        }
        match ($filters['phase']) {
            'upcoming' => $query->where('effective_from', '>', $today),
            'current' => $query->where('effective_from', '<=', $today)
                ->where(fn ($open) => $open->whereNull('effective_to')->orWhere('effective_to', '>', $today)),
            'ended' => $query->where('effective_to', '<=', $today),
            'removed' => null,
            default => null,
        };

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('id', $filters['direction'])
            ->paginate(20)->withQueryString()
            ->through(fn (SubscriptionPlanPrice $row): array => [
                ...$row->only(['id', 'country_code', 'currency_code', 'billing_period_months', 'effective_from', 'effective_to']),
                'amount' => number_format((float) $row->amount, min(4, (int) ($decimals[$row->currency_code] ?? 4)), '.', ''),
                'phase' => match (true) {
                    $row->deleted_at !== null => 'removed',
                    $row->effective_from > $today => 'upcoming',
                    $row->effective_to !== null && $row->effective_to <= $today => 'ended',
                    default => 'current',
                },
                'started' => $row->effective_from <= $today,
            ]);
    }
}
