<?php

namespace App\Services;

use App\Models\Subscriptions\ClinicSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** P04.06 read-only list of one subscription's events: filters, sort and pagination. Dates are UTC. */
class SubscriptionEventQuery
{
    public const TYPES = ['assigned', 'transitioned', 'cancelled', 'renewal_changed'];

    public function filters(Request $request): array
    {
        return $request->validate([
            'type' => ['nullable', Rule::in(self::TYPES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'sort' => ['sometimes', Rule::in(['occurred_at', 'event_type'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['type' => null, 'from' => null, 'to' => null, 'sort' => 'occurred_at', 'direction' => 'desc'];
    }

    public function paginate(ClinicSubscription $term, array $filters): LengthAwarePaginator
    {
        $day = fn (string $date, int $plus): string => ClinicSubscription::stamp(
            CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')->addDays($plus),
        );
        $query = DB::table('subscription_events')
            ->join('users', 'users.id', '=', 'subscription_events.actor_user_id')
            ->where('clinic_subscription_id', $term->id)
            ->select('subscription_events.id', 'event_type', 'old_status', 'new_status', 'reason', 'occurred_at', 'users.name as actor_name');

        if ($filters['type'] !== null) {
            $query->where('event_type', $filters['type']);
        }
        if ($filters['from'] !== null) {
            $query->where('occurred_at', '>=', $day($filters['from'], 0));
        }
        if ($filters['to'] !== null) {
            $query->where('occurred_at', '<', $day($filters['to'], 1));
        }

        return $query->orderBy($filters['sort'], $filters['direction'])->orderBy('subscription_events.id', $filters['direction'])
            ->paginate(20)->withQueryString()
            ->through(fn (object $row): array => [
                ...(array) $row,
                'occurred_at' => CarbonImmutable::parse($row->occurred_at, 'UTC')->utc()->format('Y-m-d H:i'),
            ]);
    }
}
