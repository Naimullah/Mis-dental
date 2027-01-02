<?php

namespace App\Services;

use App\Enums\ClinicSubscriptionStatus;
use App\Models\Clinics\Clinic;
use App\Models\Subscriptions\ClinicSubscription;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClinicSubscriptionQuery
{
    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(ClinicSubscriptionStatus::class)],
            'sort' => ['sometimes', Rule::in(['starts_at', 'expires_at', 'created_at'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'status' => null, 'sort' => 'starts_at', 'direction' => 'desc'];
    }

    public function coverage(Clinic $clinic, CarbonInterface $at): ?ClinicSubscription
    {
        return $clinic->subscriptions()->with('plan:id,name,code')->whereIn('status', ['trial', 'active', 'grace', 'read_only'])
            ->where('starts_at', '<=', ClinicSubscription::stamp($at))->orderByDesc('starts_at')->first();
    }

    public function paginate(Clinic $clinic, array $filters, CarbonInterface $at): LengthAwarePaginator
    {
        $query = $clinic->subscriptions()->with('plan:id,name,code');
        if (filled($filters['q'])) {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereHas('plan', fn ($plan) => $plan->whereRaw("(LOWER(code) LIKE ? ESCAPE '!' OR LOWER(name) LIKE ? ESCAPE '!')", [$term, $term]));
        }
        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('id', $filters['direction'])
            ->paginate(20)->withQueryString()->through(fn (ClinicSubscription $term): array => $this->row($term, $at));
    }

    public function row(ClinicSubscription $term, CarbonInterface $at): array
    {
        return [
            'id' => $term->id,
            'plan' => $term->plan->only(['code', 'name']),
            'starts_at' => $term->starts_at->utc()->toIso8601String(),
            'expires_at' => $term->expires_at->utc()->toIso8601String(),
            'grace_until' => $term->grace_until?->utc()->toIso8601String(),
            'auto_renew' => $term->auto_renew,
            'state' => $term->stateAt($at),
        ];
    }
}
