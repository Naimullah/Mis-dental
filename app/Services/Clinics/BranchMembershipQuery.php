<?php

namespace App\Services\Clinics;

use App\Enums\MembershipStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Users\UserBranchMembership;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

/** T04.01 server-side list of one branch's memberships: search, sort, filters and pagination. */
class BranchMembershipQuery
{
    public const SORTS = [
        'user_name' => 'users.name',
        'starts_at' => 'user_branch_memberships.starts_at',
        'ends_at' => 'user_branch_memberships.ends_at',
        'status' => 'user_branch_memberships.status',
        'created_at' => 'user_branch_memberships.created_at',
    ];

    public const PERIODS = ['current', 'upcoming', 'ended'];

    public const PAGE_SIZES = [10, 20, 50, 100];

    /** Unknown or invalid values fall back to defaults, like the other list pages. */
    public function filters(Request $request): array
    {
        $search = $request->query('q');
        $status = $request->query('status');
        $period = $request->query('period');
        $primary = $request->query('primary');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($search) ? mb_substr(trim($search), 0, 120) : '',
            'status' => is_string($status) ? MembershipStatus::tryFrom($status)?->value ?? '' : '',
            'period' => in_array($period, self::PERIODS, true) ? $period : '',
            'primary' => in_array($primary, ['yes', 'no'], true) ? $primary : '',
            'sort' => is_string($sort) && array_key_exists($sort, self::SORTS) ? $sort : 'starts_at',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
            'per_page' => in_array($size, self::PAGE_SIZES, true) ? $size : 20,
        ];
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function paginate(ClinicBranch $branch, array $filters): LengthAwarePaginator
    {
        $zone = $branch->time_zone ?? 'UTC';
        $now = UserBranchMembership::stamp(now());
        $query = UserBranchMembership::query()
            ->join('users', 'users.id', '=', 'user_branch_memberships.user_id')
            ->where('user_branch_memberships.clinic_id', $branch->clinic_id)
            ->where('user_branch_memberships.branch_id', $branch->id)
            ->select('user_branch_memberships.*', 'users.name as user_name', 'users.username', 'users.is_active as user_is_active');

        if ($filters['q'] !== '') {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(LOWER(users.name) LIKE LOWER(?) ESCAPE '!' OR LOWER(users.username) LIKE LOWER(?) ESCAPE '!' OR LOWER(users.email) LIKE LOWER(?) ESCAPE '!')",
                [$term, $term, $term]);
        }
        if ($filters['status'] !== '') {
            $query->where('user_branch_memberships.status', $filters['status']);
        }
        if ($filters['primary'] !== '') {
            $query->where('user_branch_memberships.is_primary', $filters['primary'] === 'yes');
        }
        match ($filters['period']) {
            'current' => $query->where('starts_at', '<=', $now)
                ->where(fn ($open) => $open->whereNull('ends_at')->orWhere('ends_at', '>', $now)),
            'upcoming' => $query->where('starts_at', '>', $now),
            'ended' => $query->where('ends_at', '<=', $now),
            default => null,
        };

        return $query->orderBy(self::SORTS[$filters['sort']], $filters['dir'])
            ->orderBy('user_branch_memberships.id', $filters['dir'])
            ->paginate($filters['per_page'])->appends($filters)
            ->through(fn (UserBranchMembership $row): array => [
                'id' => $row->id,
                'user_name' => $row->user_name,
                'username' => $row->username,
                'user_is_active' => (bool) $row->user_is_active,
                'starts_at' => $row->starts_at->setTimezone($zone)->format(BranchMembershipService::LOCAL_FORMAT),
                'ends_at' => $row->ends_at?->setTimezone($zone)->format(BranchMembershipService::LOCAL_FORMAT),
                'status' => $row->status->value,
                'is_primary' => $row->is_primary,
                'created_at' => $row->created_at?->setTimezone($zone)->format('Y-m-d H:i'),
            ]);
    }
}
