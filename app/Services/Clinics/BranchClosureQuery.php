<?php

namespace App\Services\Clinics;

use App\Enums\ClosurePhase;
use App\Models\Branches\BranchClosure;
use App\Models\Branches\ClinicBranch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

/** T02.06 server-side list of one branch's closures: search, sort, filters and pagination. */
class BranchClosureQuery
{
    public const SORTS = ['starts_at', 'ends_at', 'created_at', 'reason'];

    public const PAGE_SIZES = [10, 20, 50, 100];

    public const DEFAULT_PAGE_SIZE = 20;

    /** Unknown or invalid values fall back to defaults, like the other list pages. */
    /** @return array{q: string, phase: string, sort: string, dir: 'asc'|'desc', per_page: int, starts_from: string, starts_to: string, ends_from: string, ends_to: string} */
    public function filters(Request $request): array
    {
        $search = $request->query('q');
        $phase = $request->query('phase');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $filters = [
            'q' => is_string($search) ? mb_substr(trim($search), 0, 120) : '',
            'phase' => is_string($phase) && ($parsedPhase = ClosurePhase::tryFrom($phase)) !== null ? $parsedPhase->value : '',
            'sort' => in_array($sort, self::SORTS, true) ? $sort : 'starts_at',
            'dir' => $request->query('dir') === 'asc' ? 'asc' : 'desc',
            'per_page' => in_array($size, self::PAGE_SIZES, true) ? $size : self::DEFAULT_PAGE_SIZE,
        ];
        foreach (['starts_from', 'starts_to', 'ends_from', 'ends_to'] as $key) {
            $value = $request->query($key);
            $date = is_string($value) ? CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC') : false;
            $filters[$key] = $date && $date->format('Y-m-d') === $value ? $value : '';
        }

        return $filters;
    }

    /**
     * @param  array{q: string, phase: string, sort: string, dir: 'asc'|'desc', per_page: int, starts_from: string, starts_to: string, ends_from: string, ends_to: string}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginate(ClinicBranch $branch, array $filters, CarbonImmutable $now): LengthAwarePaginator
    {
        $zone = $branch->time_zone ?? 'UTC';
        $at = $now->format(BranchClosureService::UTC_FORMAT);
        $query = $branch->closures()->getQuery()->where('clinic_id', $branch->clinic_id)
            ->select(['id', 'starts_at', 'ends_at', 'reason', 'created_at'])
            ->selectRaw('(SELECT name FROM users WHERE users.id = branch_closures.created_by) AS creator_name');

        match ($filters['phase']) {
            'upcoming' => $query->where('starts_at', '>', $at),
            'active' => $query->where('starts_at', '<=', $at)->where('ends_at', '>', $at),
            'completed' => $query->where('ends_at', '<=', $at),
            default => null,
        };
        // Date filters are whole local days in the branch time zone, stored as UTC bounds.
        $bound = fn (string $day, int $plusDays): string => CarbonImmutable::createFromFormat('!Y-m-d', $day, $zone)
            ->addDays($plusDays)->utc()->format(BranchClosureService::UTC_FORMAT);
        foreach (['starts' => 'starts_at', 'ends' => 'ends_at'] as $prefix => $column) {
            if ($filters["{$prefix}_from"] !== '') {
                $query->where($column, '>=', $bound($filters["{$prefix}_from"], 0));
            }
            if ($filters["{$prefix}_to"] !== '') {
                $query->where($column, '<', $bound($filters["{$prefix}_to"], 1));
            }
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("LOWER(reason) LIKE ? ESCAPE '!'", [$term]);
        }

        $paginator = $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id', $filters['dir'])
            ->paginate($filters['per_page'])->appends($filters);

        /** @var LengthAwarePaginator<int, array<string, mixed>> $page */
        $page = $paginator->through(fn (BranchClosure $closure): array => $this->row($closure, $zone, $now) + ['creator_name' => $closure->creator_name]);

        return $page;
    }

    /** @return array<string, mixed> */
    public function row(BranchClosure $closure, string $zone, CarbonImmutable $now): array
    {
        return [
            'id' => $closure->id,
            'starts_at' => BranchClosureService::local($closure->starts_at, $zone),
            'ends_at' => BranchClosureService::local($closure->ends_at, $zone),
            'reason' => $closure->reason,
            'phase' => $closure->phase($now)->value,
            'created_at' => $closure->created_at->setTimezone($zone)->format('Y-m-d H:i'),
        ];
    }
}
