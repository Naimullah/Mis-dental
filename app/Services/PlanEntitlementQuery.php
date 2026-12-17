<?php

namespace App\Services;

use App\Models\Subscriptions\SubscriptionPlan;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlanEntitlementQuery
{
    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:64'],
            'state' => ['nullable', Rule::in(['enabled', 'disabled'])],
            'sort' => ['sometimes', Rule::in(['feature_code', 'enabled', 'limit_value'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'state' => null, 'sort' => 'feature_code', 'direction' => 'asc'];
    }

    public function paginate(SubscriptionPlan $plan, array $filters): LengthAwarePaginator
    {
        $query = $plan->entitlements();
        if (filled($filters['q'])) {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("LOWER(feature_code) LIKE ? ESCAPE '!'", [$term]);
        }
        if ($filters['state'] !== null) {
            $query->where('enabled', $filters['state'] === 'enabled');
        }
        if ($filters['sort'] === 'limit_value') {
            $query->orderByRaw('CASE WHEN limit_value IS NULL THEN 1 ELSE 0 END');
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('id')
            ->paginate(20)->withQueryString();
    }
}
