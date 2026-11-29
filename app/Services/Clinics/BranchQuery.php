<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Models\ClinicBranch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** Branch list of one clinic for platform administrators. */
class BranchQuery
{
    public const SORTS = ['code', 'name', 'status', 'created_at'];

    public const PER_PAGE = [10, 25, 50, 100];

    /** @return array{q: string, status: string, sort: string, dir: string, per_page: int} */
    public function filters(Request $request): array
    {
        $q = $request->query('q');
        $status = $request->query('status');
        $sort = $request->query('sort');
        $perPage = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 100) : '',
            'status' => in_array($status, BranchStatus::values(), true) ? $status : 'all',
            'sort' => in_array($sort, self::SORTS, true) ? $sort : 'name',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($perPage, self::PER_PAGE, true) ? $perPage : 25,
        ];
    }

    /**
     * @param  array{q: string, status: string, sort: string, dir: string}  $filters
     * @return Builder<ClinicBranch>
     */
    public function build(int $clinicId, array $filters): Builder
    {
        $query = ClinicBranch::query()->where('clinic_id', $clinicId);

        if ($filters['q'] !== '') {
            $term = '%'.addcslashes(mb_strtolower($filters['q']), '\\%_').'%';
            $query->where(fn (Builder $where) => $where
                ->whereRaw("LOWER(code) LIKE ? ESCAPE '\\'", [$term])
                ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$term]));
        }

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        return $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id');
    }
}
