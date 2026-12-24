<?php

namespace App\Services\Clinics;

use App\Models\Branches\BranchAddress;
use App\Models\Branches\ClinicBranch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class BranchAddressQuery
{
    public const TYPES = ['operating', 'entrance', 'delivery'];

    public function paginate(ClinicBranch $branch, Request $request): LengthAwarePaginator
    {
        $filters = $this->filters($request);
        $query = match ($filters['state']) {
            'deleted' => BranchAddress::onlyTrashed(),
            'all' => BranchAddress::withTrashed(),
            default => BranchAddress::query(),
        };
        $query->where('clinic_id', $branch->clinic_id)
            ->where('branch_id', $branch->id)->with('administrativeArea:id,canonical_name');
        if ($filters['type'] !== '') {
            $query->where('address_type', $filters['type']);
        }
        if ($filters['primary'] !== '') {
            $query->where('is_primary', $filters['primary'] === 'yes');
        }
        if ($filters['area'] !== '') {
            $query->where('administrative_area_id', $filters['area']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $where) => $where
                ->whereRaw("LOWER(city_or_locality) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(district_or_neighborhood) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(street_address) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(landmark) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(postal_code) LIKE ? ESCAPE '!'", [$term]));
        }

        return $query->orderBy($filters['sort'], $filters['dir'])->orderBy('id')
            ->paginate($filters['per_page'])->appends($filters);
    }

    public function filters(Request $request): array
    {
        $q = $request->query('q');
        $type = $request->query('type');
        $primary = $request->query('primary');
        $sort = $request->query('sort');
        $size = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);

        return [
            'q' => is_string($q) ? mb_substr(trim($q), 0, 120) : '',
            'type' => in_array($type, self::TYPES, true) ? $type : '',
            'primary' => in_array($primary, ['yes', 'no'], true) ? $primary : '',
            'area' => filter_var($request->query('area'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: '',
            'state' => in_array($request->query('state'), ['active', 'deleted', 'all'], true) ? $request->query('state') : 'active',
            'sort' => in_array($sort, ['city_or_locality', 'address_type', 'is_primary', 'created_at'], true) ? $sort : 'city_or_locality',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($size, [10, 25, 50, 100], true) ? $size : 25,
        ];
    }
}
