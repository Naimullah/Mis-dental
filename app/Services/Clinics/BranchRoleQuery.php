<?php

namespace App\Services\Clinics;

use App\Models\Branches\ClinicBranch;
use App\Models\Users\UserBranchMembership;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** T04.02 server-side list of one membership's roles: search, sort and pagination. */
class BranchRoleQuery
{
    public const SORTS = ['name' => 'roles.name', 'code' => 'roles.code', 'assigned_at' => 'user_branch_roles.assigned_at'];

    public const PAGE_SIZES = [10, 20, 50, 100];

    public function filters(Request $request): array
    {
        $search = $request->query('q');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($search) ? mb_substr(trim($search), 0, 120) : '',
            'sort' => is_string($sort) && array_key_exists($sort, self::SORTS) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($size, self::PAGE_SIZES, true) ? $size : 20,
        ];
    }

    public function paginate(UserBranchMembership $membership, ClinicBranch $branch, array $filters): LengthAwarePaginator
    {
        $query = DB::table('user_branch_roles')
            ->join('roles', 'roles.id', '=', 'user_branch_roles.role_id')
            ->join('users', 'users.id', '=', 'user_branch_roles.assigned_by')
            ->where('user_branch_roles.membership_id', $membership->id)
            ->select('roles.id', 'roles.name', 'roles.code', 'users.name as assigned_by_name', 'user_branch_roles.assigned_at');

        if ($filters['q'] !== '') {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("(LOWER(roles.name) LIKE LOWER(?) ESCAPE '!' OR LOWER(roles.code) LIKE LOWER(?) ESCAPE '!')", [$term, $term]);
        }

        return $query->orderBy(self::SORTS[$filters['sort']], $filters['dir'])->orderBy('roles.id', $filters['dir'])
            ->paginate($filters['per_page'])->appends($filters)
            ->through(fn (object $row): array => [
                'id' => $row->id,
                'name' => $row->name,
                'code' => $row->code,
                'assigned_by_name' => $row->assigned_by_name,
                'assigned_at' => Carbon::parse($row->assigned_at, 'UTC')->setTimezone($branch->time_zone ?? 'UTC')->format('Y-m-d H:i'),
            ]);
    }
}
