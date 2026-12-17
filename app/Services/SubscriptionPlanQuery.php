<?php

namespace App\Services;

use App\Enums\SubscriptionPlanStatus;
use App\Models\Subscriptions\SubscriptionPlan;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionPlanQuery
{
    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(SubscriptionPlanStatus::class)],
            'sort' => ['sometimes', Rule::in(['code', 'name', 'status', 'created_at'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'status' => null, 'sort' => 'code', 'direction' => 'asc'];
    }

    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = SubscriptionPlan::query();
        if (filled($filters['q'])) {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(LOWER(code) LIKE ? ESCAPE '!' OR LOWER(name) LIKE ? ESCAPE '!')", [$term, $term]);
        }
        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('id', $filters['direction'])
            ->paginate(20)->withQueryString();
    }
}
